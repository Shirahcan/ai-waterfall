<?php

namespace Shirahcan\AiClient;

use GuzzleHttp\Client as Guzzle;
use Shirahcan\AiClient\Exceptions\AdminNotConfiguredException;
use Shirahcan\AiClient\Exceptions\AiOverBudgetException;
use Shirahcan\AiClient\Exceptions\AiPausedException;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Shirahcan\AiClient\Exceptions\AiUnavailableException;
use Shirahcan\AiClient\Exceptions\AllProvidersFailedException;
use Shirahcan\AiClient\Exceptions\NoCompliantCredentialException;
use Throwable;

/**
 * Talks to ai-service over loopback.
 *
 * ⚠ IT HOLDS NO PROVIDER KEYS, AND MUST NEVER LEARN HOW TO. A client that carried
 * its own keys as a "fallback" would recreate the per-product duplication this
 * whole programme exists to end, and would do it invisibly - working fine right
 * up until two products were benching the same provider quota separately again.
 * If the service is unreachable, that is an outage to report, not a reason to
 * route around it.
 *
 * ⚠ Its config is base_url, trust_key and timeout. NOTHING ELSE. The moment a
 * product's config names a provider or a model, that product has an opinion about
 * routing and the single source of truth has leaked back out.
 */
class AiClient
{
    /** Bytes per socket read while consuming an SSE stream. See readEvents(). */
    public const STREAM_READ_BYTES = 128;

    /** Seconds a chat turn may go silent (a product tool running) before the read gives up. */
    public const CHAT_READ_TIMEOUT = 120;

    public function __construct(
        private string $baseUrl,
        private string $trustKey,
        private int $timeout = 60,
        private ?Guzzle $http = null,
        /**
         * ⚠ A SEPARATE KEY FOR ADMINISTERING THE VAULT, AND USUALLY UNSET.
         *
         * Only a product with an AI admin console needs one. It must NOT be the
         * same string as `$trustKey`: that key travels on every generation call
         * this product makes, so it is the one most likely to leak - one already
         * did, into a chat transcript, on 2026-10-12 - and it must therefore be
         * able to do the least. See {@see admin()}.
         */
        private string $adminKey = '',
    ) {
        $this->http ??= new Guzzle([
            'base_uri' => rtrim($this->baseUrl, '/').'/',
            'timeout'  => $this->timeout,
        ]);
    }

    /**
     * The caller's latency caps for the next call, or null to leave them to the
     * service.
     *
     * ⚠ THESE ARE NOT ADVISORY, AND LOSING THEM IS A REAL DEFECT. A caller that
     * caps a provider at 6 seconds is protecting an INLINE request: blow the
     * budget and it takes a gateway timeout, which kills its own "degrade to
     * something deterministic" branch before that branch can run. Until these
     * crossed the wire the service silently substituted its own 30s default, so
     * every such cap was quietly discarded the moment a product migrated.
     */
    private ?float $budgetSeconds = null;
    private ?int $perProviderTimeout = null;

    public function withBudget(?float $budgetSeconds, ?int $perProviderTimeout = null): static
    {
        $clone = clone $this;
        $clone->budgetSeconds = $budgetSeconds;
        $clone->perProviderTimeout = $perProviderTimeout;

        return $clone;
    }

    /** @var array<int, array{provider: string, model?: string}>|null */
    private ?array $preferredModels = null;

    private ?string $routeKey = null;

    /**
     * Ask the service to try these (provider, model) pairs FIRST.
     *
     * ⚠ THE SERVICE HAS HONOURED THIS SINCE IT WAS WRITTEN AND NO CLIENT COULD
     * SEND IT. Its executor reorders eligible credentials by preference; its
     * controller never read the field off the wire, so the capability existed
     * and was unreachable from outside.
     *
     * Portify's case-outcome verdict is the caller that needs it: a PAID deep
     * verdict escalates the model by case complexity, and from the day Portify's
     * seam shipped (2026-09-19) that escalation was dropped at the boundary - a
     * client paid for a deeper read and got whatever answered first, which on
     * that bench is a free flash-lite rung. Found 2026-10-22.
     *
     * ⚠ ADVISORY, NEVER AUTHORISING. It only REORDERS credentials the walk was
     * already allowed to use, so it cannot reach a disabled credential, cannot
     * escape the paid-tier restriction a sensitive task carries, and cannot
     * clear anything for client documents. A pair with no eligible credential is
     * skipped. Ask for a stronger model; you cannot ask for a forbidden one.
     *
     * ⚠ A CLONE, LIKE withBudget(). The client is a singleton, so a preference
     * set in place would push one caller's model choice onto the next request
     * handled by the same worker.
     *
     * @param  array<int, array{provider: string, model?: string}>  $pairs
     */
    public function withPreferredModels(array $pairs): static
    {
        $clone = clone $this;
        $clone->preferredModels = $pairs === [] ? null : array_values($pairs);

        return $clone;
    }

    /**
     * Use a NAMED preference ladder for this call (`assess.case.outcome:deep`).
     *
     * PREFER THIS TO withPreferredModels(). A route is decided on the service's
     * vault console, so a product names WHICH ladder it wants and an admin
     * decides which models stand on it - moving a tier from one model to another
     * is then a screen change, not a deploy of every product that named the
     * model in its own code. An explicit withPreferredModels() still wins.
     *
     * A CLONE, like every other with*(): the client is a singleton.
     */
    public function withRoute(string $routeKey): static
    {
        $clone = clone $this;
        $clone->routeKey = $routeKey === '' ? null : $routeKey;

        return $clone;
    }

    /** The levels a call may ask for (1.59.0), lowest first. */
    public const LEVELS = ['normal', 'pro', 'expert'];

    /** The efforts a call may ask for (1.59.0). */
    public const EFFORTS = ['low', 'medium', 'high'];

    private ?string $level = null;

    private ?string $effort = null;

    private ?int $maxOutputTokens = null;

    /**
     * How capable a model this call should run on (1.59.0): `normal` (the ordinary waterfall), `pro`, or
     * `expert`. The service puts the level's own models first and each lower level's after them, then the
     * call's own ladder, so a level never fails a call: Expert with no Opus key is answered by Pro, and the
     * answer says which level answered ({@see AiStreamEvent::servedLevel()}, {@see AiResult::$level}). The
     * models behind each level are an admin's decision on Task routing (`_level:pro`, `_level:expert`).
     * An unknown value is dropped, never sent. A CLONE, like every other with*().
     */
    public function withLevel(?string $level): static
    {
        $clone = clone $this;
        $clone->level = in_array($level, self::LEVELS, true) && $level !== 'normal' ? $level : null;

        return $clone;
    }

    /**
     * How hard the model should think (1.59.0): `low`, `medium`, `high`, as each provider takes it (Claude's
     * effort, a gpt-oss reasoning effort, a Gemini thinking level or budget). Unset, every request is what
     * it was (streams think at low). A CLONE.
     */
    public function withEffort(?string $effort): static
    {
        $clone = clone $this;
        $clone->effort = in_array($effort, self::EFFORTS, true) ? $effort : null;

        return $clone;
    }

    /**
     * How long this call's answer may be, in output tokens (1.59.0: "make the output length configurable
     * per call"). Wins over the template's own `max_output_tokens:`, which wins over each model's default;
     * the service keeps it within 256 and what the model can write. An answer that still stops at the
     * ceiling says so ({@see AiResult::$cutOff}, {@see AiStreamEvent::cutOff()}). A CLONE.
     */
    public function withMaxOutput(?int $tokens): static
    {
        $clone = clone $this;
        $clone->maxOutputTokens = $tokens !== null && $tokens > 0 ? max(256, min($tokens, 128000)) : null;

        return $clone;
    }

    /**
     * The caller's own identifiers, recorded on every usage row this call makes.
     *
     * ⚠ WHY THE SERVICE NEEDS THIS AT ALL. `ai_usage` carried product, task,
     * provider, model, tier, tokens, cost and outcome - but nothing saying WHOSE
     * question a row was. So Portify kept a second ledger (11,853 rows against
     * the service's 3,547) with its own cost calculator and its own copy of the
     * rate table, purely to answer "what did this case cost to run". Two copies
     * of a changeable fact is the defect shape this estate keeps paying for.
     *
     * ⚠ IDENTIFIERS, NOT CONTENT, AND THE SERVICE ENFORCES THAT. The service
     * stores no prompts and no completions, deliberately - client documents and
     * supplier invoices pass through it, and a usage table holding their text
     * would be a second, unscanned copy of the estate's most sensitive data. The
     * bag is capped at 10 keys of 80 characters, so a sentence does not fit. Put
     * ids in it, never a question or a name.
     *
     * ⚠ `_key` IS THE ONE INDEXED VALUE, AND YOU CHOOSE IT. Only you know
     * which of your ids is worth asking questions about later, and the service
     * must not learn what a `case_id` means - the moment it does, it has an
     * opinion about your domain.
     *
     * ⚠ A CLONE, LIKE withBudget(). The client is a singleton, so mutating in
     * place would leak one user's correlation onto the next request handled by
     * the same worker - which is worse than no correlation at all, because the
     * row would be confidently attributed to the wrong person.
     *
     * @param  array<string, string>  $correlation  e.g.
     *   `['_key' => 'case:9e3f', 'user_id' => '…', 'source' => 'web']`
     */
    public function withCorrelation(array $correlation): static
    {
        $clone = clone $this;
        $clone->correlation = $correlation === [] ? null : $correlation;

        return $clone;
    }

    /** @var array<string, string>|null */
    private ?array $correlation = null;

    /**
     * Forced-JSON generation from a system + user prompt.
     *
     * @deprecated 1.35.0 for a product feature: put the prompt in a template (`resources/ai-tasks`, `ai:tasks-sync`)
     *             and call {@see runTask()}. A prompt in code is invisible to the console and to evals.
     */
    public function generateJson(string $task, string $system, string $prompt, ?int $maxRepairs = null): AiResult
    {
        return $this->call([
            'task' => $task, 'mode' => 'json', 'system' => $system,
            'prompt' => $prompt, 'max_repairs' => $maxRepairs,
        ]);
    }

    /**
     * Run one of this product's tasks from its template held in ai-service
     * (`POST /v1/tasks/{key}/run`, 1.30). The product sends VARIABLES, never a prompt: the
     * system prompt, prompt, output contract, route and sensitivity are the template's,
     * synced from the product's own files with `ai:tasks-sync`.
     *
     * The usual per-call options still apply (`withCorrelation`, `withBudget`, a persona),
     * and `$media` turns the run into a vision call. A missing variable is refused (422)
     * before any spend, as an {@see Exceptions\AiRequestRefusedException}.
     *
     * @param  array<string, string|int|float|bool|null>  $vars
     * @param  list<array{mime: string, data: string, filename?: string}>  $media  base64 data
     */
    public function runTask(string $key, array $vars, array $media = []): AiResult
    {
        return $this->call(['vars' => $vars === [] ? new \stdClass() : $vars, 'media' => $media],
            'api/v1/tasks/'.rawurlencode($key).'/run');
    }

    /**
     * Sync this product's task templates (`PUT /v1/tasks`): a new version is written only for
     * a template whose content changed. Returns `{written: [{key, version}], unchanged: [key]}`.
     *
     * @param  list<array<string, mixed>>  $tasks
     * @return array<string, mixed>
     */
    public function syncTasks(array $tasks, ?string $updatedBy = null): array
    {
        return $this->putJson('api/v1/tasks', array_filter(['tasks' => $tasks, 'updated_by' => $updatedBy], fn ($v) => $v !== null));
    }

    /**
     * The templates this product has live in ai-service, and the shared ones it may load:
     * `{tasks: [{key, version, mode, route_key, sensitive, checksum, updated_at}], shared: [...]}`.
     *
     * @return array{tasks: list<array<string, mixed>>, shared: list<array<string, mixed>>}
     */
    public function liveTasks(): array
    {
        $body = $this->getJson('api/v1/tasks');

        return ['tasks' => array_values((array) ($body['tasks'] ?? [])), 'shared' => array_values((array) ($body['shared'] ?? []))];
    }

    /**
     * Plain prose, for when the OUTPUT is itself a markup language.
     *
     * @deprecated 1.35.0 for a product feature: put the prompt in a template (`resources/ai-tasks`, `ai:tasks-sync`)
     *             and call {@see runTask()}. A prompt in code is invisible to the console and to evals.
     */
    public function generateText(string $task, string $system, string $prompt): AiResult
    {
        return $this->call(['task' => $task, 'mode' => 'text', 'system' => $system, 'prompt' => $prompt]);
    }

    /**
     * The same generation, streamed token by token.
     *
     * ⚠ THIS EXISTS SO NOBODY HAND-ROLLS IT. A product that wants streaming and
     * finds no method here will reach for the loopback URL directly, and in
     * doing so re-implement the trust key, the base URL, the product identity,
     * the socket timeouts and the error translation - all five of which live in
     * this class precisely so there is ONE of each. The moment two callers reach
     * the service two different ways, every future change to the wire has two
     * homes and they drift. If streaming needs something this method lacks, add
     * it HERE.
     *
     * ⚠ `$field` IS THE COMMON CASE, NOT THE EXCEPTION. Almost every AI call on
     * this estate asks for JSON and reads one key out of it - Porter's composer
     * says `Return ONLY JSON: {"answer": string}`. Pass `field: 'answer'` and the
     * service streams the characters of that value as they are generated, rather
     * than streaming `{"ans`. Omit it only when the whole output is prose.
     *
     * ⚠ THE RETURNED GENERATOR DRIVES THE SOCKET. Nothing is read until it is
     * iterated, and abandoning it mid-way leaves the request open until the
     * connection is collected - call {@see cancelStream()} if you stop early,
     * which is what makes a stop REAL rather than a disconnect the provider
     * never hears about.
     *
     * @param  ?callable(string $streamId): void  $onOpen  Receives the stream id
     *   the moment it arrives, so a cancel is possible from the very next tick
     *   rather than only after the first token.
     * @return iterable<AiStreamEvent>
     *
     * @throws AiUnavailableException When the service is unreachable, refuses
     *   the request, or the stream ends without a terminal event.
     */
    public function generateStream(
        string $task,
        string $system,
        string $prompt,
        ?string $field = null,
        ?callable $onOpen = null,
    ): iterable {
        $body = array_filter([
            'task'                 => $task,
            'system'               => $system,
            'prompt'               => $prompt,
            'field'                => $field,
            'budget_seconds'       => $this->budgetSeconds,
            'correlation'          => $this->correlation,
            'persona'              => $this->persona,
            'audience'             => $this->personaAudience,
            'per_provider_timeout' => $this->perProviderTimeout,
            'assistant'            => $this->assistantBlock,
            ...$this->tuning(),
        ], fn ($v) => $v !== null && $v !== []);

        yield from $this->openStream('api/v1/generate/stream', $body, $onOpen);
    }

    /**
     * One of this product's task templates, STREAMED (2026-11-07): the service renders the template
     * exactly as {@see runTask()} does, then streams its tokens through the ordinary stream endpoint,
     * with the same real cancel ({@see cancelStream()}). The template's persona, named ladder and
     * sensitivity apply as they do on a buffered run. A run that carries files cannot stream (call
     * {@see runTask()}); a JSON template streams the one `$field` named.
     *
     * @param  array<string, scalar|null>  $vars
     * @param  ?callable(string $streamId): void  $onOpen
     * @return iterable<AiStreamEvent>
     *
     * @throws AiUnavailableException When the service is unreachable or refuses the run.
     */
    public function runTaskStream(string $key, array $vars, ?string $field = null, ?callable $onOpen = null, bool $reasoning = false): iterable
    {
        $body = array_filter([
            'vars'                 => $vars === [] ? new \stdClass() : $vars,
            'field'                => $field,
            // Thinking mode (1.58.0): the model's reasoning streams as `reasoning` events before its answer.
            'reasoning'            => $reasoning ? true : null,
            'budget_seconds'       => $this->budgetSeconds,
            'correlation'          => $this->correlation,
            'persona'              => $this->persona,
            'audience'             => $this->personaAudience,
            'per_provider_timeout' => $this->perProviderTimeout,
            'route_key'            => $this->routeKey,
            'assistant'            => $this->assistantBlock,
            ...$this->tuning(),
        ], fn ($v) => $v !== null && $v !== []);

        // A canned answer (1.97.0) streams as the same events a real run sends, before the pause: nothing is sent.
        if (($canned = $this->cannedFor($body, 'api/v1/tasks/'.rawurlencode($key).'/run')) !== null) {
            yield from $this->cannedEvents($canned, $field, false);

            return;
        }

        yield from $this->openStream('api/v1/tasks/'.rawurlencode($key).'/run/stream', $body, $onOpen);
    }

    /**
     * Open an SSE stream and read its events: the ONE place the stream wire lives (socket timeouts,
     * headers, error translation), for a raw generation and a template run alike.
     *
     * @param  array<string, mixed>  $body
     * @return iterable<AiStreamEvent>
     */
    private function openStream(string $path, array $body, ?callable $onOpen): iterable
    {
        $this->guardPaused();
        try {
            $response = $this->http->post($path, [
                'headers'     => $this->headers() + ['Accept' => 'text/event-stream'],
                'json'        => $body,
                'http_errors' => false,
                /*
                 * ⚠ BOTH OF THESE, OR IT IS NOT A STREAM. `stream => true` stops
                 * Guzzle buffering the whole body before returning; `timeout => 0`
                 * stops the socket being cut while the stream is legitimately open.
                 * A stream is bounded by its own terminal event and by the caller
                 * cancelling, never by a fixed wall clock measured from the start.
                 */
                'stream'      => true,
                'timeout'     => 0,
                'read_timeout' => $this->timeout,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 300) {
            // A refusal arrives as ordinary JSON, not as SSE.
            $decoded = json_decode((string) $response->getBody(), true) ?: [];

            throw $this->errorFor($status, $decoded);
        }

        yield from $this->readEvents($response->getBody(), $onOpen);
    }

    /**
     * Stop a stream at the provider, not just at this socket.
     *
     * ⚠ HANGING UP IS NOT STOPPING. Dropping the connection leaves the provider
     * call running to completion and billed - the work is done, nobody reads it,
     * and the money is spent anyway. This tells the service to stop, which is the
     * difference between a Stop button that means something and one that only
     * changes what the user can see.
     *
     * Safe to call for a stream that has already finished; that is a `false`, not
     * an error, so a fire-and-forget cancel on an already-complete turn is fine.
     */
    public function cancelStream(string $streamId): bool
    {
        try {
            $response = $this->http->delete('api/v1/generate/stream/'.rawurlencode($streamId), [
                'headers'     => $this->headers(),
                'http_errors' => false,
                'timeout'     => 5,
            ]);
        } catch (Throwable) {
            /*
             * ⚠ A FAILED CANCEL MUST NOT PROPAGATE. The caller has already told
             * its user the turn is stopped; throwing here would either resurrect
             * a spinner or surface an error for something the user did on
             * purpose. Report false and let the stream's own terminal event or
             * the dropped socket end it.
             */
            return false;
        }

        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        return (bool) ($decoded['cancelled'] ?? false);
    }

    /**
     * Run one chat turn in ai-service's chat engine (`POST /v1/chat/turns`).
     *
     * The service runs a tool-using loop and calls THIS product's tools back with
     * the input's `toolToken`; this method streams its events to `$onEvent` as
     * they arrive (token, tool, card, discard) and returns the finished turn.
     *
     * ⚠ `discard` MEANS UN-PAINT what was shown for the current step: a provider
     * died mid-answer and the next one restarts it. A consumer that keeps
     * appending shows two answers glued together.
     *
     * ⚠ STOP IT WITH {@see cancelStream()} and the id `$onOpen` received: the turn
     * shares the stream registry, so the same cancel stops a turn at the provider.
     *
     * @param  ?callable(AiStreamEvent $event): void  $onEvent
     * @param  ?callable(string $streamId): void  $onOpen
     *
     * @throws AiUnavailableException When the service is unreachable, refuses, errors
     *   mid-turn, or the stream ends without `final`.
     */
    public function chatTurn(Chat\ChatTurnInput $input, ?callable $onEvent = null, ?callable $onOpen = null): Chat\ChatTurnResult
    {
        $body = $input->toWire() + array_filter(['correlation' => $this->correlation], fn ($v) => $v !== null && $v !== []);

        // A canned turn (1.97.0), keyed `chat.turn` (the product reads the persona and page in the body to choose):
        // the same events a real turn sends, ending in `final`, so every consumer paints it as a real answer.
        if (($canned = $this->cannedFor(['task' => self::CANNED_CHAT_TASK] + $body, 'api/v1/chat/turns')) !== null) {
            return $this->consumeTurn($this->cannedEvents($canned, null, true), $onEvent);
        }

        $this->guardPaused();
        try {
            $response = $this->http->post('api/v1/chat/turns', [
                'headers'      => $this->headers() + ['Accept' => 'text/event-stream'],
                'json'         => $body,
                'http_errors'  => false,
                // As generateStream: a stream ends on its terminal event, never on a wall clock.
                'stream'       => true,
                'timeout'      => 0,
                // ⚠ LONGER THAN A GENERATION'S. Nothing flows while the engine waits on one of the
                // product's own tools (a data agent can take a minute), and a read timeout sized
                // for token gaps would kill a turn that is working.
                'read_timeout' => max($this->timeout, self::CHAT_READ_TIMEOUT),
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw $this->errorFor($status, json_decode((string) $response->getBody(), true) ?: []);
        }

        return $this->consumeTurn($this->readEvents($response->getBody(), $onOpen), $onEvent);
    }

    /**
     * Resume a turn one of this product's tools deferred (`POST /v1/chat/turns/continue`).
     *
     * A tool that answers `{status: "deferred", ticket, label}` ends the turn with
     * `$result->deferred`; the product's job does the slow work and hands its
     * result back here under that ticket. The engine runs the rest of the SAME
     * loop and returns the answer, written from the data. Returns null when the
     * turn is no longer waiting (expired, or already resumed), so the caller can
     * fall back to writing its own answer.
     *
     * @param  array{ok: bool, result?: mixed, error?: string, card?: array<string, mixed>}  $outcome  what the tool would have returned
     *
     * @throws AiUnavailableException|AiOverBudgetException When the service is unreachable or refuses.
     */
    public function continueTurn(string $ticket, array $outcome, ?string $toolToken = null): ?Chat\ChatTurnResult
    {
        $this->guardPaused();
        try {
            $response = $this->http->post('api/v1/chat/turns/continue', [
                'headers'     => $this->headers(),
                'json'        => array_filter(['ticket' => $ticket, 'outcome' => $outcome, 'tool_token' => $toolToken], fn ($v) => $v !== null),
                'http_errors' => false,
                // The rest of the loop may still call one of this product's tools.
                'timeout'     => max($this->timeout, self::CHAT_READ_TIMEOUT) + 60,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        if ($status === 404 && ($decoded['error'] ?? null) === 'unknown_ticket') {
            return null;
        }
        if ($status < 200 || $status >= 300 || ! is_array($decoded['final'] ?? null)) {
            throw $this->errorFor($status, $decoded);
        }

        return Chat\ChatTurnResult::fromFinal($decoded['final']);
    }

    /**
     * Publish an event to one of this product's channels (one conversation,
     * usually), for a panel that is open on it. `$data` is the product's own
     * shape (its message, as its panel renders it); the service only relays it.
     *
     * @param  array<string, mixed>  $data
     * @return int the event id
     *
     * @throws AiUnavailableException When the service is unreachable or refuses.
     */
    public function publishChatEvent(string $channel, string $type, array $data): int
    {
        $decoded = $this->postJson('api/v1/chat/channels/'.rawurlencode($channel).'/events', ['type' => $type, 'data' => $data]);

        return (int) ($decoded['id'] ?? 0);
    }

    /**
     * Stream one of this product's channels for up to `$wait` seconds, handing
     * each event after `$after` to `$onEvent` as it lands. Returns the last id
     * seen, which the next call passes as `$after`: a reconnect never replays.
     *
     * The product's own route proxies this to the browser, behind its auth and
     * its ownership check; ai-service is loopback-only.
     *
     * @param  callable(int $id, string $type, array<string, mixed> $data): void  $onEvent
     *
     * @throws AiUnavailableException When the service is unreachable or refuses.
     */
    public function chatEvents(string $channel, int $after, callable $onEvent, int $wait = 55): int
    {
        try {
            $response = $this->http->get('api/v1/chat/channels/'.rawurlencode($channel).'/events', [
                'headers'      => $this->headers() + ['Accept' => 'text/event-stream'],
                'query'        => ['after' => $after, 'wait' => $wait],
                'http_errors'  => false,
                'stream'       => true,
                'timeout'      => 0,
                // A comment arrives every 15s; a line silent for longer is dead.
                'read_timeout' => 30,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw $this->errorFor($status, json_decode((string) $response->getBody(), true) ?: []);
        }

        $body = $response->getBody();
        $buffer = '';
        while (! $body->eof()) {
            $chunk = $body->read(self::STREAM_READ_BYTES);
            if ($chunk === '') {
                continue;
            }
            $buffer = str_replace("\r\n", "\n", $buffer.$chunk);

            while (($cut = strpos($buffer, "\n\n")) !== false) {
                $frame = substr($buffer, 0, $cut);
                $buffer = substr($buffer, $cut + 2);
                $id = null;
                foreach (explode("\n", $frame) as $line) {
                    if (str_starts_with($line, 'id:')) {
                        $id = (int) trim(substr($line, 3));
                    }
                }
                $event = $this->parseFrame($frame);
                if ($event === null) {
                    continue;
                }
                if ($event->type === 'idle') {
                    return max($after, (int) ($event->data['after'] ?? $after));
                }
                if ($id !== null) {
                    $after = max($after, $id);
                    $onEvent($id, $event->type, $event->data);
                }
            }
        }

        return $after;
    }

    /**
     * Fold a chat turn's events into its result. Shared with the fake, so a test
     * exercises the same reading of `final` / `error` / `cancelled` as production.
     *
     * @param  iterable<AiStreamEvent>  $events
     */
    protected function consumeTurn(iterable $events, ?callable $onEvent): Chat\ChatTurnResult
    {
        $streamId = null;

        foreach ($events as $event) {
            if ($event->type === AiStreamEvent::OPEN) {
                $streamId = $event->streamId();
            }

            if ($onEvent !== null) {
                $onEvent($event);
            }

            if ($event->type === AiStreamEvent::FINAL) {
                return Chat\ChatTurnResult::fromFinal($event->data, $streamId);
            }

            if ($event->type === AiStreamEvent::ERROR || $event->type === AiStreamEvent::CANCELLED) {
                throw new AiUnavailableException('The chat turn did not finish: '
                    .(string) ($event->data['message'] ?? $event->data['reason'] ?? $event->type));
            }
        }

        throw new AiUnavailableException('The chat turn ended without completing.');
    }

    /**
     * Parse an SSE body into typed events.
     *
     * ⚠ FRAMES SPLIT ACROSS CHUNKS, AND A PARSER THAT ASSUMES OTHERWISE WORKS ON
     * LOCALHOST AND CORRUPTS ON A REAL NETWORK. `data: {"te` and `xt":"hi"}`
     * routinely arrive as two reads. So bytes are buffered until a blank line
     * terminates a frame, never parsed per chunk.
     *
     * @return iterable<AiStreamEvent>
     */
    private function readEvents(mixed $stream, ?callable $onOpen): iterable
    {
        $buffer = '';
        $sawTerminal = false;

        while (! $stream->eof()) {
            /*
             * ⚠ SMALL READS, OR NOTHING STREAMS. On the streamed transport a read
             * blocks until it has the requested bytes or the body ends, and a whole
             * answer is well under 8KB, so `read(8192)` returned every token at once
             * at the very end: measured 2026-10-29, 100 tokens all at 4.38s. One token
             * frame is ~60-80 bytes, so 128 hands each one over as it arrives.
             */
            $chunk = $stream->read(self::STREAM_READ_BYTES);

            if ($chunk === '') {
                continue;
            }

            $buffer .= $chunk;

            // Normalise CRLF so a proxy that rewrites line endings cannot hide a
            // frame boundary from the split below.
            $buffer = str_replace("\r\n", "\n", $buffer);

            while (($cut = strpos($buffer, "\n\n")) !== false) {
                $frame = substr($buffer, 0, $cut);
                $buffer = substr($buffer, $cut + 2);

                $event = $this->parseFrame($frame);

                if ($event === null) {
                    continue;
                }

                if ($event->type === AiStreamEvent::OPEN && $onOpen !== null) {
                    $id = $event->streamId();
                    if ($id !== null) {
                        $onOpen($id);
                    }
                }

                yield $event;

                if ($event->isTerminal()) {
                    $sawTerminal = true;

                    return;
                }
            }
        }

        if (! $sawTerminal) {
            /*
             * ⚠ A STREAM THAT JUST STOPS IS A FAILURE, NOT A SUCCESS. Without
             * this the caller sees the tokens it already had, no error, and a
             * truncated half-answer that reads as finished prose - and acts on
             * it. Ending without `done` / `cancelled` / `error` means the
             * connection died mid-answer, and that has to be said out loud.
             */
            throw new AiUnavailableException('The stream ended without completing.');
        }
    }

    private function parseFrame(string $frame): ?AiStreamEvent
    {
        $type = null;
        $data = '';

        foreach (explode("\n", $frame) as $line) {
            if (str_starts_with($line, ':')) {
                continue; // a keep-alive comment
            }

            if (str_starts_with($line, 'event:')) {
                $type = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                // Multiple data: lines concatenate, per the SSE spec.
                $data .= ($data === '' ? '' : "\n").trim(substr($line, 5));
            }
        }

        if ($type === null || $type === '') {
            return null;
        }

        $decoded = $data === '' ? [] : (json_decode($data, true) ?: []);

        return new AiStreamEvent($type, is_array($decoded) ? $decoded : []);
    }

    /**
     * A multi-turn conversation with YOUR JSON schema enforced.
     *
     * This is how a caller keeps a structured, stateful exchange - Porter's intake
     * turn, a finance assistant's verdict - without the service ever learning what
     * that structure MEANS.
     *
     * ⚠ THE PAYLOAD IS PROVIDER-NEUTRAL, AND IT HAS TO BE. An earlier version of
     * this method was called invokeRaw() and took "a provider-shaped payload the
     * CALLER built". That cannot work across a waterfall: you do not know whether
     * Claude, Gemini or Grok will answer, and their wire formats are mutually
     * invalid. A payload shaped for one is an HTTP 400 from the others, which the
     * waterfall reads as "that provider failed" - so a single shape mismatch walks
     * the whole ladder and comes back as "all providers failed".
     *
     * Send the system prompt and an ordered list of {role, content} turns. Each
     * adapter inside the service projects that into its own format.
     *
     * @param  list<array{role: string, content: string}>  $messages  Roles are `user`/`assistant`.
     * @param  array<string, mixed>  $schema  Your JSON Schema. The service never owns one.
     * @param  string  $schemaName  The model SEES this (it becomes Claude's tool
     *   name), so if your system prompt says "call the submit_next_turn tool", pass
     *   that exact name here or the instruction points at nothing.
     * @param  list<string>  $requiredKeys  Drives the schema-repair retry. The
     *   service enforces presence; the SEMANTIC check stays with you.
     *
     * @deprecated 1.35.0 for a product feature: a `mode: structured` template and {@see runTask()}.
     */
    public function generateStructured(
        string $task,
        string $system,
        array $messages,
        array $schema = [],
        string $schemaName = 'structured_output',
        array $requiredKeys = [],
        ?int $maxRepairs = null,
    ): AiResult {
        return $this->call([
            'task'          => $task,
            'mode'          => 'structured',
            'system'        => $system,
            'messages'      => array_values($messages),
            'json_schema'   => $schema,
            'schema_name'   => $schemaName,
            'required_keys' => $requiredKeys,
            'max_repairs'   => $maxRepairs,
        ]);
    }

    /**
     * Forced-JSON generation where the model READS attached images/PDFs directly,
     * instead of OCR text.
     *
     * ⚠ THIS SENDS THE DOCUMENT ITSELF. For Portify that means a real client's
     * passport, bank statement or IRCC letter crossing the hop as bytes. The
     * service treats the task as SENSITIVE when it is listed in its
     * `sensitive_tasks` config, and then only a credential a human has explicitly
     * cleared may serve it - so an uncleared estate REFUSES with
     * NoCompliantCredentialException rather than quietly falling back to a free
     * training-tier provider. Treat that refusal as the control working.
     *
     * A provider with no vision support is SKIPPED, exactly as in-process, so a
     * mixed bench degrades to its vision-capable rungs rather than failing.
     *
     * @param  list<array{mime: string, bytes: string, filename?: ?string}>  $media
     *   Raw bytes, NOT base64; this encodes them.
     */
    public function generateFromMedia(
        string $task,
        string $system,
        string $prompt,
        array $media,
        ?int $maxRepairs = null,
    ): AiResult {
        return $this->call([
            'task'        => $task,
            'mode'        => 'media',
            'system'      => $system,
            'prompt'      => $prompt,
            'media'       => array_values(array_map(fn (array $m) => [
                'mime'     => $m['mime'],
                'data'     => base64_encode($m['bytes']),
                'filename' => $m['filename'] ?? null,
            ], $media)),
            'max_repairs' => $maxRepairs,
            /*
             * ⚠ ALWAYS TRUE FOR MEDIA, REGARDLESS OF THE TASK NAME. A call that
             * attaches a document IS a call that sends a document, whatever it is
             * called - so this does not wait for the task to appear on the
             * service's sensitive list. The flag can only TIGHTEN; a task already
             * listed there stays sensitive whatever a caller sends.
             */
            'sensitive'   => true,
        ]);
    }

    /**
     * Text in, vector out, from the estate's ONE embedding model.
     *
     * ⚠ THE SERVICE CHOOSES THE MODEL, NOT YOU. The result names it; keep that
     * name beside every stored vector and rebuild your index when it changes.
     * There is deliberately no `$model` parameter: a product that picks its own
     * embedding model has an opinion about routing, which is the leak this
     * package exists to prevent.
     *
     * The input is REFUSED (422, surfaced as AiUnavailableException), not
     * truncated, when it exceeds the service's limit. Where to cut a long
     * document is your decision.
     *
     * @throws AiUnavailableException|AllProvidersFailedException|AiOverBudgetException|NoCompliantCredentialException
     */
    public function embed(string $task, string $text, bool $sensitive = false): AiEmbedding
    {
        $body = array_filter([
            'task'           => $task,
            'input'          => $text,
            'sensitive'      => $sensitive ?: null,
            'budget_seconds' => $this->budgetSeconds,
            'correlation'    => $this->correlation,
        ], fn ($v) => $v !== null);

        $options = [];
        if ($this->budgetSeconds !== null) {
            $options['timeout'] = $this->budgetSeconds + 15;
        }

        $this->guardPaused();
        try {
            $response = $this->http->post('api/v1/embed', $options + [
                'headers'     => $this->headers(),
                'json'        => $body,
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status  = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        if ($status >= 200 && $status < 300) {
            return AiEmbedding::fromArray($decoded);
        }

        throw $this->errorFor($status, $decoded);
    }

    /** The estate's credential picture, including the shared bench. */
    /**
     * Which models are usable right now, as a typed report.
     *
     * ⚠ PREFER THIS OVER credentialStatus(). The raw array leaves every product
     * to work out for itself whether a rung is usable, and three mechanisms can
     * take one out of rotation - a rate-limit bench, an open circuit, a learned
     * prompt-size ceiling. Four products deriving that independently is four
     * chances to disagree about one credential.
     *
     * Cached like the usage report and for the same reason: a status tile on a
     * dashboard should not put the service under load on every page render. The
     * TTL is short by default because a bench can clear at any moment.
     */
    public function modelStatus(?int $cacheSeconds = 30): AiModelStatus
    {
        if ($cacheSeconds === null || $cacheSeconds <= 0) {
            return AiModelStatus::fromArray($this->credentialStatus());
        }

        return AiModelStatus::fromArray(
            $this->remember('ai_waterfall:model_status', $cacheSeconds, fn () => $this->credentialStatus())
        );
    }

    public function credentialStatus(): array
    {
        return $this->get('api/v1/credentials/status');
    }

    /**
     * Tokens, spend and savings, as the raw response. No argument means the
     * combined estate view.
     *
     * Prefer {@see usageReport()} in product code: a typed carrier stops every
     * caller indexing the same string keys and drifting when a key is renamed.
     * This stays for anything that genuinely wants the untouched payload.
     */
    /**
     * This product's AI attempts, line by line, newest first (P21h). One row per provider attempt.
     *
     * @param  array{days?: int, task?: string, provider?: string, outcome?: string}  $filters
     * @return array{calls: list<array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function usageCalls(array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $payload = $this->get('api/v1/usage/calls', array_filter($filters, fn ($v) => $v !== null && $v !== '') + ['page' => $page, 'per_page' => $perPage]);

        return ['calls' => array_values((array) ($payload['calls'] ?? [])), 'meta' => (array) ($payload['meta'] ?? [])];
    }

    /**
     * This product's own context limits (ai-service ContextLimits, 2026-11-25), keyed by limit: what its turns read and
     * whether an admin decided it. A product reads its console window here instead of keeping its own number.
     *
     * @return array<string, array{tokens: int, default_tokens: int, configured: bool}>
     */
    public function contextLimits(): array
    {
        $out = [];
        foreach ((array) ($this->get('api/v1/context-limits')['context_limits'] ?? []) as $row) {
            if (is_array($row) && isset($row['limit'])) {
                $out[(string) $row['limit']] = ['tokens' => (int) ($row['tokens'] ?? 0), 'default_tokens' => (int) ($row['default_tokens'] ?? 0), 'configured' => (bool) ($row['configured'] ?? false)];
            }
        }

        return $out;
    }

    public function usage(array $query = []): array
    {
        return $this->get('api/v1/usage', $query);
    }

    /**
     * The same figures, typed.
     *
     * ⚠ THE SERVICE COMPUTES, THE PRODUCT READS. This is the single source of
     * truth for "what did AI cost": the service owns the rates, the credential
     * TIER that served each call, and therefore the only correct answer. A
     * product cannot know the tier and so cannot price its own calls - Portify
     * tried, and its ledger reported $114.71 of spend from free providers that
     * never charged a penny.
     *
     * ⚠ NO ARGUMENT IS THE ESTATE VIEW. `['product' => 'portify']` narrows it.
     * One shape answers both questions, because two shapes are two places for
     * the same figure to drift.
     *
     * ⚠ CACHING IS OPT-IN AND STALENESS IS VISIBLE. A cached report carries the
     * `to` timestamp from the moment it was FETCHED, not the moment it is read,
     * so a surface showing it is showing its own as-of date without needing a
     * separate "cached at" field to be plumbed and kept honest.
     *
     * Use a TTL for anything a user loads repeatedly - a dashboard hitting the
     * service on every page render turns a reporting call into traffic. Leave it
     * null for a CLI or a one-off, where a fresh read costs nothing.
     *
     * @param  array<string,mixed>  $query  product, task, provider, from, to
     * @param  int|null  $cacheSeconds  null fetches every time
     */
    public function usageReport(array $query = [], ?int $cacheSeconds = null): AiUsageReport
    {
        if ($cacheSeconds === null || $cacheSeconds <= 0) {
            return AiUsageReport::fromArray($this->usage($query));
        }

        return AiUsageReport::fromArray(
            $this->remember($this->usageCacheKey($query), $cacheSeconds, fn () => $this->usage($query))
        );
    }

    /**
     * Cache read-through that FAILS OPEN.
     *
     * ⚠ A CACHE FAULT MUST NOT BECOME A REPORTING OUTAGE. This package runs in
     * four products with different cache drivers, and one misconfigured store
     * should degrade to a slower correct answer, never to no answer. Any
     * throwable from the cache falls through to a direct fetch.
     *
     * @param  callable():array<string,mixed>  $fetch
     * @return array<string,mixed>
     */
    private function remember(string $key, int $seconds, callable $fetch): array
    {
        try {
            if (! class_exists(\Illuminate\Support\Facades\Cache::class)) {
                return $fetch();
            }

            $cached = \Illuminate\Support\Facades\Cache::get($key);

            if (is_array($cached)) {
                return $cached;
            }

            $fresh = $fetch();

            \Illuminate\Support\Facades\Cache::put($key, $fresh, $seconds);

            return $fresh;
        } catch (Throwable) {
            return $fetch();
        }
    }

    /**
     * ⚠ THE QUERY IS PART OF THE KEY. Two different windows or product filters
     * are two different answers, and sharing one key would serve the estate
     * total to a caller that asked for one product - a wrong number presented
     * with total confidence.
     *
     * @param  array<string,mixed>  $query
     */
    private function usageCacheKey(array $query): string
    {
        ksort($query);

        return 'ai_waterfall:usage:'.md5((string) json_encode($query));
    }

    /**
     * This product's own usage, without it having to know its own name.
     *
     * ⚠ THE PRODUCT NAME COMES FROM THE TRUST KEY, NOT FROM CONFIG. A product
     * that spells its own name in a query can spell it wrong - and `finance` vs
     * `finance-suite` has already been exactly that trap in this estate. The
     * service resolves the caller from the key it authenticated, so asking it
     * "who am I" cannot disagree with who it just decided you were.
     *
     * @param  array<string,mixed>  $query  additional filters: task, from, to
     * @param  int|null  $cacheSeconds  null fetches every time
     */
    public function myUsageReport(array $query = [], ?int $cacheSeconds = null): AiUsageReport
    {
        $product = (string) ($this->get('api/v1/whoami')['product'] ?? '');

        if ($product === '') {
            throw new AiUnavailableException(
                'ai-service did not name this caller, so its own usage cannot be scoped. '
                .'Use usageReport(["product" => ...]) if you must name it yourself.'
            );
        }

        return $this->usageReport($query + ['product' => $product], $cacheSeconds);
    }

    /** Is the service reachable at all? Never throws; for health surfaces. */
    public function isReachable(): bool
    {
        try {
            $this->get('api/health');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{level: ?string, effort: ?string, max_output_tokens: ?int} the call's tuning (nulls are dropped) */
    private function tuning(): array
    {
        return ['level' => $this->level, 'effort' => $this->effort, 'max_output_tokens' => $this->maxOutputTokens];
    }

    private function call(array $body, string $path = 'api/v1/generate'): AiResult
    {
        $body['budget_seconds']       = $this->budgetSeconds;
        $body['correlation']          ??= $this->correlation;
        $body['persona']              ??= $this->persona;
        $body['audience']             ??= $this->personaAudience;
        $body['per_provider_timeout'] = $this->perProviderTimeout;
        $body['preferred_models']     = $this->preferredModels;
        $body['route_key']            = $this->routeKey;
        $body['assistant']            ??= $this->assistantBlock;
        $body += $this->tuning();

        $body = array_filter($body, fn ($v) => $v !== null && $v !== []);

        /*
         * ⚠ THE SOCKET MUST OUTLIVE THE WORK BY A MARGIN, NOT BY NOTHING. If the
         * HTTP timeout equalled the waterfall budget, a run that used its full
         * budget would be cut off by this client a fraction before the service
         * returned its answer - and the caller would see a connection failure
         * where the estate had actually succeeded. The margin covers the hop and
         * the service's own bookkeeping.
         */
        $options = [];
        if ($this->budgetSeconds !== null) {
            $options['timeout'] = $this->budgetSeconds + 15;
        }

        if (($canned = $this->cannedFor($body, $path)) !== null) {
            return $canned;
        }
        $this->guardPaused();
        try {
            $response = $this->http->post($path, $options + [
                'headers' => $this->headers(),
                'json'    => $body,
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            /*
             * ⚠ THE SERVICE BEING DOWN MUST LOOK LIKE TODAY'S FAILURE, not a new
             * one. Every existing caller already catches "all providers failed" and
             * falls back to a deterministic path; handing them an unfamiliar
             * exception would turn a degraded feature into an unhandled error.
             */
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status  = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        if ($status >= 200 && $status < 300) {
            return AiResult::fromArray($decoded);
        }

        throw $this->errorFor($status, $decoded);
    }

    /**
     * Translate a service refusal into the exception its caller already handles.
     *
     * ⚠ ONE TRANSLATION, SHARED BY THE BUFFERED AND STREAMING PATHS. This used to
     * live inline in `call()`; the moment `generateStream()` needed the same
     * mapping it became a fact with two homes, and the two would have drifted the
     * first time a new `error` code was added to the service.
     *
     * @param  array<string, mixed>  $decoded
     */
    private function errorFor(int $status, array $decoded): Throwable
    {
        return match ($decoded['error'] ?? null) {
            // Distinct on purpose: "raise the cap or find the loop" is a different
            // job from "the providers are down", and a caller that cannot tell them
            // apart sends an operator to the wrong place.
            'over_budget' => new AiOverBudgetException($decoded['message'] ?? 'Over budget.'),
            'no_compliant_credential' => new NoCompliantCredentialException(
                $decoded['message'] ?? 'No credential is cleared for this sensitive task.'
            ),
            'all_providers_failed' => new AllProvidersFailedException(
                $decoded['message'] ?? 'Every provider refused.',
                $decoded['attempts'] ?? []
            ),
            /*
             * ⚠ A PAGE THAT CANNOT BE FETCHED IS NOT AN OUTAGE. The research
             * fetch endpoint answers 422 `not_fetchable` for an unsafe,
             * unreachable or empty page, and that is a fact about one URL.
             * Mapped to AiUnavailableException it would read as "ai-service is
             * down" and every caller's outage branch would fire for a single
             * bad link.
             */
            // A page that cannot be RENDERED, a busy browser, or a box without one: each means "use a
            // plain fetch", never "ai-service is down" (1.55.0).
            'not_renderable', 'busy', 'render_unavailable' => new AllProvidersFailedException(
                $decoded['message'] ?? 'That page could not be rendered.',
                []
            ),
            'not_fetchable' => new AllProvidersFailedException(
                $decoded['message'] ?? 'That page could not be fetched.',
                []
            ),

            /*
             * ⚠ A SEARCH-SPECIFIC 503 IS AN OUTAGE WITH A DIFFERENT REMEDY:
             * add a `kind = search` credential. It is not folded into
             * `no_credential` because an operator told "no credential" looks at
             * the generation bench, which is full and healthy and has nothing
             * to do with it.
             */
            'no_search_credential' => new AllProvidersFailedException(
                $decoded['message'] ?? 'No web-search credential is configured.',
                []
            ),

            // Same shape as search: the remedy is a `kind = transcription` key cleared for personal
            // data, not anything on the generation bench.
            'no_transcription_credential' => new AllProvidersFailedException(
                $decoded['message'] ?? 'No transcription credential cleared for personal data is configured.',
                []
            ),

            /*
             * ⚠ A QUERY THAT COULD NOT BE EMBEDDED IS NOT AN OUTAGE OF THIS
             * SERVICE, and the remedy is the same as every provider refusing:
             * fall back to lexical retrieval. Left on `default` it arrived as
             * "ai-service returned an error (HTTP 503)", which sends a reader to
             * check whether the service is up - it is - instead of at the
             * embedding credential that actually refused.
             */
            'embedding_unavailable' => new AllProvidersFailedException(
                $decoded['message'] ?? 'The query could not be embedded.',
                $decoded['attempts'] ?? []
            ),

            default => $status >= 400 && $status < 500
                /*
                 * ⚠ THE SERVICE ANSWERED AND REFUSED: it is healthy and the
                 * request was wrong, and its own message usually says exactly
                 * what to fix. Reported as an outage, that message was thrown
                 * away. The refusal type SUBCLASSES AiUnavailableException, so
                 * every existing degrade path still catches it unchanged.
                 */
                ? new AiRequestRefusedException(
                    $decoded['message'] ?? 'ai-service refused the request (HTTP '.$status.').',
                    $status,
                    isset($decoded['error']) ? (string) $decoded['error'] : null,
                )
                : new AiUnavailableException(
                    ($decoded['message'] ?? 'ai-service returned an error').' (HTTP '.$status.')'
                ),
        };
    }

    /**
     * Web search and page fetching.
     *
     * A separate surface rather than more methods here, so a caller cannot
     * reach for `generateJson()` with a search task and be charged for a walk
     * down the wrong ladder - and so a product testing research does not have
     * to queue generation results into the fake.
     */
    public function research(): AiResearch
    {
        return new AiResearch($this);
    }

    /** Pictures of the product's own pages: social cards (1.70.0, shared program E2d). */
    public function render(): AiRender
    {
        return new AiRender($this);
    }

    /**
     * Speech to text through the vault (service P20f2, 2026-10-24).
     *
     * ⚠ ONLY KEYS CLEARED FOR PERSONAL DATA ARE USED. A recording is a person speaking, so with no
     * cleared transcription key the service refuses (AllProvidersFailedException) rather than send
     * the audio to a provider nobody decided may hold it.
     *
     * @return array{text: string, duration_seconds: ?float, language: ?string, provider: string, latency_ms: int}
     *
     * @throws AiUnavailableException|AllProvidersFailedException|AiOverBudgetException
     */
    /** Someone is waiting on the words (dictation, hands-free): the service uses its cloud keys only. */
    public const LANE_LIVE = 'live';

    /** Nobody is waiting live (a voice note, an intro video): the service tries its own Whisper first. Call it from a queued job. */
    public const LANE_BATCH = 'batch';

    public function transcribe(string $bytes, string $filename, string $task, ?string $language = null, ?string $prompt = null, string $lane = self::LANE_LIVE): array
    {
        $multipart = [
            ['name' => 'task', 'contents' => $task],
            ['name' => 'audio', 'contents' => $bytes, 'filename' => $filename],
            // 1.90 (self-hosted-stt 03a): the service picks its credentials by lane.
            ['name' => 'lane', 'contents' => $lane],
        ];

        if ($language !== null && $language !== '') {
            $multipart[] = ['name' => 'language', 'contents' => $language];
        }

        // 1.42 (live dictation): names and terms the speaker may say, so the provider spells them right.
        if ($prompt !== null && trim($prompt) !== '') {
            $multipart[] = ['name' => 'prompt', 'contents' => mb_substr(trim($prompt), 0, 1000)];
        }

        $this->guardPaused();
        try {
            $response = $this->http->post('api/v1/transcribe', [
                'headers'     => $this->headers(),
                'multipart'   => $multipart,
                'http_errors' => false,
                // Audio takes longer than a prompt; the provider's own limit is the real ceiling. The batch lane may
                // run on a small box's CPU and wait behind another note: 15 minutes, from a queued job.
                'timeout'     => max($this->timeout, $lane === self::LANE_BATCH ? 900 : 180),
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        if ($status >= 200 && $status < 300) {
            return [
                'text'             => (string) ($decoded['text'] ?? ''),
                'duration_seconds' => isset($decoded['duration_seconds']) ? (float) $decoded['duration_seconds'] : null,
                'language'         => isset($decoded['language']) ? (string) $decoded['language'] : null,
                'provider'         => (string) ($decoded['provider'] ?? ''),
                'latency_ms'       => (int) ($decoded['latency_ms'] ?? 0),
            ];
        }

        throw $this->errorFor($status, $decoded);
    }

    /**
     * Whether LIVE dictation can be offered right now (1.90, self-hosted-stt 02c). False once every cloud key is past
     * 95% of its daily allowance or benched: hide the live mic and offer a voice note, which `batch_available` says
     * can still be transcribed. Cheap (no audio, no provider call), but still not on every keystroke: cache it briefly.
     *
     * @return array{live_available: bool, batch_available: bool, retry_at: ?string, reason: ?string}
     *
     * @throws AiUnavailableException
     */
    public function transcriptionAvailability(): array
    {
        try {
            $response = $this->http->get('api/v1/transcribe/availability', ['headers' => $this->headers(), 'http_errors' => false, 'timeout' => $this->timeout]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }
        $decoded = json_decode((string) $response->getBody(), true) ?: [];
        if ($response->getStatusCode() >= 300) {
            throw $this->errorFor($response->getStatusCode(), $decoded);
        }

        return [
            'live_available'  => (bool) ($decoded['live_available'] ?? false),
            'batch_available' => (bool) ($decoded['batch_available'] ?? false),
            'retry_at'        => isset($decoded['retry_at']) ? (string) $decoded['retry_at'] : null,
            'reason'          => isset($decoded['reason']) ? (string) $decoded['reason'] : null,
        ];
    }

    /**
     * Text to speech through the vault (1.84, 2026-12-03; first caller: Portify's recorded walkthrough demos). The
     * service picks the provider from its speech credentials; the audio comes back whole, with who spoke it.
     *
     * @param  string  $voice  one of the service's voices (alloy, ash, ballad, coral, echo, fable, nova, onyx, sage, shimmer, verse)
     * @return array{audio: string, mime: string, provider: string, characters: int}
     *
     * @throws AiUnavailableException|AllProvidersFailedException|AiOverBudgetException
     */
    /**
     * A 2-to-6-word name for something a person asked for, made the way a chat's title is (1.86, 2026-12-03; first
     * caller: Portify's Porter work-session card). Call it from a queued job, never inside a request.
     *
     * @throws AiUnavailableException|AllProvidersFailedException|AiOverBudgetException
     */
    public function name(string $text, string $task): string
    {
        $this->guardPaused();
        try {
            $response = $this->http->post('api/v1/name', [
                'headers' => $this->headers(), 'json' => ['task' => $task, 'text' => mb_substr($text, 0, 8000)],
                'http_errors' => false, 'timeout' => $this->timeout,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }
        $decoded = json_decode((string) $response->getBody(), true) ?: [];
        if ($response->getStatusCode() >= 300) {
            throw $this->errorFor($response->getStatusCode(), $decoded);
        }

        return trim((string) ($decoded['title'] ?? ''));
    }

    /**
     * The voices speak() takes, and whether this product may speak at all (a speech credential it can use), with the
     * reason when it cannot. 1.85.
     *
     * @return array{available: bool, reason: ?string, voices: list<array{id: string, label: string, kind: string}>}
     *
     * @throws AiUnavailableException
     */
    public function speechVoices(): array
    {
        try {
            $response = $this->http->get('api/v1/speak/voices', ['headers' => $this->headers(), 'http_errors' => false, 'timeout' => $this->timeout]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }
        $decoded = json_decode((string) $response->getBody(), true) ?: [];
        if ($response->getStatusCode() >= 300) {
            throw $this->errorFor($response->getStatusCode(), $decoded);
        }

        return [
            'available' => (bool) ($decoded['available'] ?? false),
            'reason'    => isset($decoded['reason']) ? (string) $decoded['reason'] : null,
            // 1.88: `kind` says whether the id is a voice profile (spoken by every provider) or a legacy raw voice.
            // 1.89: a profile also carries `provider_voices` (provider => that provider's voice), so a product that makes
            // speech itself (Kokoro in a browser) speaks in the profile's own voice.
            // 1.92: a profile also says what it sounds like (gender, accent, language, description), null when unsaid.
            'voices'    => array_values(array_map(fn ($v) => [
                'id' => (string) ($v['id'] ?? ''), 'label' => (string) ($v['label'] ?? ''), 'kind' => (string) ($v['kind'] ?? 'voice'),
            ] + (is_array($v['provider_voices'] ?? null) ? ['provider_voices' => array_map('strval', $v['provider_voices'])] : [])
              + (($v['kind'] ?? null) === 'profile' ? array_map(
                  static fn ($f) => is_string($f) && $f !== '' ? $f : null,
                  ['gender' => $v['gender'] ?? null, 'accent' => $v['accent'] ?? null, 'language' => $v['language'] ?? null, 'description' => $v['description'] ?? null],
              ) : []), (array) ($decoded['voices'] ?? []))),
        ];
    }

    public function speak(string $text, string $voice, string $task, string $format = 'mp3', float $speed = 1.0, ?string $pinProvider = null): array
    {
        $this->guardPaused();
        // 1.88: speed and a pinned provider ride only when asked for, so a call that names neither is the 1.84 body.
        $body = ['task' => $task, 'text' => $text, 'voice' => $voice, 'format' => $format];
        if (abs($speed - 1.0) > 0.001) {
            $body['speed'] = round($speed, 2);
        }
        if ($pinProvider !== null && $pinProvider !== '') {
            $body['pin_provider'] = $pinProvider;
        }
        try {
            $response = $this->http->post('api/v1/speak', [
                'headers'     => $this->headers(),
                'json'        => $body,
                'http_errors' => false,
                'timeout'     => max($this->timeout, 90),
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return [
                'audio'      => (string) $response->getBody(),
                'mime'       => $response->getHeaderLine('Content-Type') ?: 'audio/mpeg',
                'provider'   => $response->getHeaderLine('X-Speech-Provider'),
                'characters' => (int) $response->getHeaderLine('X-Speech-Characters'),
                // 1.88: the provider's own voice id, HIT when the shared clip cache answered, and the clip's key.
                'voice'      => $response->getHeaderLine('X-Speech-Voice'),
                'cache'      => $response->getHeaderLine('X-Speech-Cache'),
                'hash'       => $response->getHeaderLine('X-Speech-Hash'),
            ];
        }

        throw $this->errorFor($status, json_decode((string) $response->getBody(), true) ?: []);
    }

    /**
     * The stored voice this call should speak in, and to whom.
     *
     * The CALLER names it; the SERVICE owns the text. That split is the point:
     * the product knows which of its assistants is talking and to which role,
     * and the service holds the words so the person who owns them can edit them
     * rather than wait for a deploy.
     *
     * ⚠ AUDIENCE IS SEPARATE, BECAUSE ROLE-BLIND PERSONA IS THE RECURRING
     * DEFECT. A practising consultant was told "I am software, not a person, and
     * not your consultant" - correct for a client, wrong for the professional
     * who IS the consultant. One voice for everybody is how that happens.
     *
     * ⚠ A CLONE, LIKE withBudget(). The client is a singleton, so mutating in
     * place would put one audience voice into the next request handled by the
     * same worker.
     *
     * ⚠ DO NOT SET IT FOR AN EXTRACTION OR A CLASSIFICATION. Those want a
     * machine-readable answer; house style there buys nothing and costs tokens
     * on every call.
     */
    public function withPersona(string $persona, ?string $audience = null): static
    {
        $clone = clone $this;
        $clone->persona = $persona;
        $clone->personaAudience = $audience;

        return $clone;
    }

    private ?string $persona = null;
    private ?string $personaAudience = null;

    /*
     * ⚠ THE BASE ASSISTANT (1.56, owner 2026-11-08): "that should be the base Porter everywhere
     * (persona + voice + full knowledge of the platform + etc) so Porter doesn't sound different in
     * places". A product NAMES its assistant once (`AI_ASSISTANT=porter`); a call names the SURFACE it
     * runs on, and ai-service composes the assistant's identity, who is asking, the product's
     * knowledge and the rules true everywhere ahead of the surface's own template. The kit ships no
     * product's words: they are the assistant's record and persona rows in the service.
     */
    private ?string $assistantKey = null;

    /** @var array{key?: string, surface: string, audience?: string, mode: string, knowledge_query?: string}|null */
    private ?array $assistantBlock = null;

    /** This client speaking as the named assistant (a clone, like every per-call setting). */
    public function forAssistant(?string $key): static
    {
        $clone = clone $this;
        $clone->assistantKey = $key !== null && trim($key) !== '' ? trim($key) : null;

        return $clone;
    }

    public function assistantKey(): ?string
    {
        return $this->assistantKey;
    }

    /**
     * The next calls run on this surface as the base assistant: a clone carrying the `assistant` block
     * ai-service frames the call from. `$knowledgeQuery` is the person's ask, so the product's knowledge
     * for it is found and given to a one-shot task. A `silent` surface sends no block (nothing added).
     *
     * @param  string|Assistant\Surface  $surface  a registered surface, or its key
     * @param  string|null  $mode  overrides the surface's own mode; default `grounded` for a bare key
     */
    public function surface(string|Assistant\Surface $surface, ?string $audience = null, ?string $knowledgeQuery = null, ?string $mode = null): static
    {
        $key = $surface instanceof Assistant\Surface ? $surface->key() : $surface;
        $mode ??= $surface instanceof Assistant\Surface ? $surface->mode() : Assistant\Surface::GROUNDED;
        if (! in_array($mode, [Assistant\Surface::CONVERSATION, Assistant\Surface::GROUNDED, Assistant\Surface::SILENT], true)) {
            throw new \InvalidArgumentException("Unknown assistant mode [{$mode}].");
        }

        $clone = clone $this;
        $clone->assistantBlock = $mode === Assistant\Surface::SILENT ? null : array_filter([
            'key'             => $this->assistantKey,
            'surface'         => $key,
            'audience'        => $audience !== null && $audience !== '' ? $audience : null,
            'mode'            => $mode,
            'knowledge_query' => $knowledgeQuery !== null && trim($knowledgeQuery) !== '' ? mb_substr(trim($knowledgeQuery), 0, 2000) : null,
        ], static fn ($v) => $v !== null);

        return $clone;
    }

    /** The `assistant` block the next call sends, or null (no frame: the call is as before). */
    public function assistantBlock(): ?array
    {
        return $this->assistantBlock;
    }

    /**
     * The assistant's complete identity from the service (name, product name, look, voice key,
     * identity per audience, surfaces), or null when the product has not published it.
     *
     * @return array<string, mixed>|null
     */
    public function assistantRecord(?string $key = null): ?array
    {
        $key ??= $this->assistantKey;
        if ($key === null) {
            return null;
        }

        try {
            $body = $this->getJson('api/v1/assistants/'.rawurlencode($key));
        } catch (Exceptions\AiRequestRefusedException $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }

        return is_array($body['assistant'] ?? null) ? $body['assistant'] : null;
    }

    /**
     * Create the assistant, or change the fields sent (`display_name`, `product_name`,
     * `voice_persona_key`, `look` {avatar_url, greetings}, `surfaces`, `status`).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function publishAssistant(string $key, array $fields): array
    {
        $body = $this->putJson('api/v1/assistants/'.rawurlencode($key), $fields);

        return (array) ($body['assistant'] ?? []);
    }

    /** Manage this product stored voices. */
    public function personas(): AiPersonas
    {
        return new AiPersonas($this);
    }

    /**
     * One assistant turn: plan, use the product's own tools, answer.
     *
     * ⚠ THE LOOP RUNS HERE, IN THE PRODUCT'S PROCESS, AND THE TOOLS RUN HERE
     * TOO. ai-service decides WHAT to do next; this product decides whether the
     * viewer may do it and then does it. Letting the service drive the loop and
     * call back would give the box that holds every AI provider key in the
     * estate the ability to act AS A USER inside every product - and would give
     * each product's permission model two enforcers.
     *
     * ⚠ THE PERSONA IS NAMED HERE AND OWNED BY THE SERVICE. Pass the key and
     * the audience; the voice itself comes from the persona registry at the
     * service's own choke point, so changing how an assistant sounds is a row,
     * not a deploy.
     *
     * @param  string  $task  the usage-ledger task name for every step of the turn
     */
    public function assistant(
        string $persona,
        ?string $audience = null,
        string $system = '',
        string $task = 'assistant.turn',
    ): Assistant\AssistantTurn {
        return new Assistant\AssistantTurn(
            // Persona and audience ride on a CLONE, like every other per-call
            // setting here: the client is a singleton, and one audience's voice
            // leaking into the next request would be a user hearing an answer
            // written for somebody else's role.
            $this->withPersona($persona, $audience),
            $task,
            $system,
        );
    }

    /**
     * This product's knowledge SERVING INDEX in the service: sync it, prune it,
     * search it semantically.
     *
     * ⚠ THE AUTHORITY STAYS IN YOUR PRODUCT. What is true - and whether an
     * entry still names a route that exists - belongs where your own tests can
     * fail on it. This is the index built from that corpus, which lives beside
     * the one embedding model because vectors from two models are not
     * comparable and the failure is silent.
     */
    public function knowledge(): AiKnowledge
    {
        return new AiKnowledge($this);
    }

    /**
     * This product's conversations: start a thread, append a turn, read a page, erase.
     *
     * ⚠ THE SERVICE HOLDS THE TRANSCRIPT AND CANNOT IDENTIFY THE PERSON. `owner_ref` is YOUR
     * id for them and nothing in the service can map it to a human - what is centralised is
     * the text, not the identity. So authorisation stays yours: the trust key proves which
     * PRODUCT is calling, never which person, and you decide who may read a thread exactly as
     * you decide who may read a case.
     *
     * ⚠ THIS IS A STORE, NOT A CACHE. Unlike {@see knowledge()}, where the authority stays in
     * your product and only the index lives in the service, here the service IS the authority -
     * that is the estate's own pattern, proven in calendar-service and video-service, and
     * `Meeting.php` says so in its own docblock. Keep your row's own foreign keys and this
     * thread's id; let the summary scalars hydrate.
     *
     * ⚠ AND THE TRANSCRIPT IS ENCRYPTED AT REST, WITH A RETENTION WINDOW THAT RUNS. Both were
     * conditions, not features: a store that kept everything for ever would be a liability
     * holding a client's immigration history on the box that holds every provider key. Expect
     * a thread to be GONE one day, and render that rather than reporting it.
     */
    public function conversations(): AiConversations
    {
        return new AiConversations($this);
    }

    /**
     * Assistant spaces (1.57): one person's place with this product's assistant, holding their
     * conversations, memory, input history and the panel's state. See `AiSpaces`.
     */
    public function spaces(): AiSpaces
    {
        return new AiSpaces($this);
    }

    /**
     * Specializations (1.64): named guides for one kind of output, owned by the product's admins. See
     * `AiSpecializations`.
     */
    public function specializations(): AiSpecializations
    {
        return new AiSpecializations($this);
    }

    /**
     * What an assistant remembers about a person (P19e). Encrypted, scoped to this product's
     * trust key, and erased with the person's conversations.
     */
    public function memory(): AiMemoryStore
    {
        return new AiMemoryStore($this);
    }

    /**
     * The estate's AI vault: credentials, clearances, caps, the kill switch and
     * the trust keys other products call with.
     *
     * ⚠ IT USES A DIFFERENT KEY, AND THE SEPARATION IS THE SAFETY MODEL. The
     * ordinary trust key travels on every generation call this product makes -
     * it is the key most likely to leak, and one already did, into a chat
     * transcript, on 2026-10-12. If these endpoints answered to it, every
     * product's hot-path key would silently be an estate-wide root key able to
     * mint trust keys and clear a credential to receive client passports.
     *
     * ⚠ AND IT THROWS, RATHER THAN DEGRADING, WHEN NO ADMIN KEY IS SET. A
     * console with no key would otherwise show empty screens and an operator
     * would conclude the vault was empty. {@see AdminNotConfiguredException} is
     * a RuntimeException on purpose, so a product's AI degrade paths do not
     * absorb what is really a deployment mistake.
     */
    public function admin(): AiAdmin
    {
        if (trim($this->adminKey) === '') {
            throw AdminNotConfiguredException::make();
        }

        /*
         * A clone carrying the admin key as its bearer token, so every admin
         * call still goes through the one `errorFor()` mapping rather than a
         * second transport with its own idea of what a 403 means. Cloning also
         * keeps the admin key off the shared singleton: nothing that was handed
         * the client for generation can reach the vault with it.
         */
        $asAdmin = clone $this;
        $asAdmin->trustKey = $this->adminKey;

        return new AiAdmin($asAdmin);
    }

    /**
     * Can this product administer the vault at all?
     *
     * For a console to render "ask an operator with SSH access" instead of
     * throwing on page load - which is the right shape for a screen that a
     * product may legitimately not be authorised to show.
     */
    public function canAdminister(): bool
    {
        return trim($this->adminKey) !== '';
    }

    /**
     * One request to the service with its status and body handed back AS THEY ARE, for the
     * Site management console proxy ({@see \Shirahcan\AiClient\Laravel\Console\ConsoleProxyController}).
     *
     * ⚠ IT DOES NOT MAP ERRORS, on purpose. A console shows the service's own 422 ("the
     * product does not send {{tone}}") beside the field it is about; turning that into a typed
     * exception and back would lose the field. Only "unreachable" throws, as everywhere else.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: array<string, mixed>}
     *
     * @throws AiUnavailableException|AdminNotConfiguredException
     */
    public function forward(string $method, string $path, array $query = [], array $body = [], bool $asAdmin = false): array
    {
        $client = $this;
        if ($asAdmin) {
            if (trim($this->adminKey) === '') {
                throw AdminNotConfiguredException::make();
            }
            $client = clone $this;
            $client->trustKey = $this->adminKey;
        }

        $options = ['headers' => $client->headers(), 'http_errors' => false, 'query' => $query];
        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            // Sent as an object even when empty: the service validates a JSON body.
            $options['json'] = $body === [] ? new \stdClass : $body;
        }

        try {
            $response = $client->http->request(strtoupper($method), $path, $options);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $decoded = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    /** The caller's budget for the next call, for surfaces that forward it. */
    public function budgetSecondsOrNull(): ?float
    {
        return $this->budgetSeconds;
    }

    /**
     * POST a JSON body and return the decoded success payload.
     *
     * ⚠ PUBLIC BECAUSE THE SIBLING SURFACES NEED IT, AND SHARED BECAUSE THE
     * ERROR MAPPING MUST NOT BE WRITTEN TWICE. Every typed failure this package
     * promises - over budget, no compliant credential, all providers failed,
     * unreachable - is decided in `errorFor()`. A second surface that posted
     * with its own try/catch would map them slightly differently, and the
     * product's four carefully distinct `catch` blocks would start behaving
     * differently depending on which endpoint they came from. That is the
     * duplicate-derivation defect with an outage attached.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws AiUnavailableException|AllProvidersFailedException|AiOverBudgetException|NoCompliantCredentialException
     */
    public function postJson(string $path, array $body): array
    {
        if (preg_match(self::PAID_PATHS, $path) === 1) {
            $this->guardPaused();
        }
        $options = [];

        /*
         * The transport timeout sits ABOVE the caller's budget, never equal to
         * it. The service enforces the budget and answers; if the socket gave
         * up at the same instant the caller would see an unreachable service
         * instead of the real, attributed failure the service was about to
         * send.
         */
        if ($this->budgetSeconds !== null) {
            $options['timeout'] = $this->budgetSeconds + 15;
        }

        try {
            $response = $this->http->post($path, $options + [
                'headers'     => $this->headers(),
                'json'        => $body,
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status  = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        throw $this->errorFor($status, $decoded);
    }

    /**
     * GET a JSON payload, with the same typed error mapping as postJson().
     *
     * ⚠ PUBLIC AND SHARED FOR THE SAME REASON postJson() IS: every typed
     * failure this package promises is decided in errorFor(), and a sibling
     * surface with its own try/catch would map them slightly differently - so a
     * product four carefully distinct catch blocks would behave differently
     * depending on which endpoint they came from.
     *
     * @return array<string, mixed>
     */
    public function getJson(string $path, array $query = []): array
    {
        try {
            $response = $this->http->get($path, [
                'headers' => $this->headers(),
                'query' => $query,
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        throw $this->errorFor($status, $decoded);
    }

    /**
     * POST a multipart upload (a file plus fields), with the same typed error mapping as postJson() (1.95.0,
     * document anonymizer). Paid paths honour the pause like every other.
     *
     * @param  list<array<string, mixed>>  $multipart  Guzzle multipart parts
     * @return array<string, mixed>
     */
    public function postMultipart(string $path, array $multipart, int $timeout = 120): array
    {
        if (preg_match(self::PAID_PATHS, $path) === 1) {
            $this->guardPaused();
        }
        try {
            $response = $this->http->post($path, ['headers' => $this->headers(), 'multipart' => $multipart,
                'http_errors' => false, 'timeout' => max($this->timeout, $timeout)]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];
        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        throw $this->errorFor($status, $decoded);
    }

    /**
     * GET raw bytes (a file), with the same typed error mapping on failure (1.95.0, document anonymizer).
     *
     * @return array{bytes: string, content_type: string, filename: ?string}
     */
    public function getBytes(string $path): array
    {
        try {
            $response = $this->http->get($path, ['headers' => $this->headers(), 'http_errors' => false, 'timeout' => max($this->timeout, 120)]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            preg_match('/filename="([^"]+)"/', $response->getHeaderLine('Content-Disposition'), $m);

            return ['bytes' => (string) $response->getBody(), 'content_type' => $response->getHeaderLine('Content-Type'),
                'filename' => $m[1] ?? null];
        }

        throw $this->errorFor($status, json_decode((string) $response->getBody(), true) ?: []);
    }

    /** The layout-preserving document anonymizer (1.95.0). */
    public function anonymizer(): AiAnonymizer
    {
        return new AiAnonymizer($this);
    }

    /** Document tools (1.98.0): a document's language, for a translated view. */
    public function documents(): AiDocuments
    {
        return new AiDocuments($this);
    }

    /**
     * PATCH a partial change, with the same typed error mapping.
     *
     * ⚠ PATCH RATHER THAN PUT FOR A REASON THE CALLER MUST KNOW: the service
     * treats absent fields as UNTOUCHED. Sending a whole row back is how a
     * console turns "disable this credential" into "blank its model and its
     * allow-list", which breaks the row for a reason unrelated to the button
     * that was pressed.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function patchJson(string $path, array $body): array
    {
        return $this->send('patch', $path, $body);
    }

    /**
     * PUT a full replacement, with the same typed error mapping.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function putJson(string $path, array $body): array
    {
        return $this->send('put', $path, $body);
    }

    /**
     * ⚠ ONE PLACE THAT TURNS A RESPONSE INTO A RESULT OR A TYPED FAILURE. Every
     * promise this package makes is decided in `errorFor()`, so a sibling verb
     * with its own try/catch would map the same service reply slightly
     * differently - and a product's four carefully distinct `catch` blocks would
     * then behave differently depending on which endpoint they came from.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $body): array
    {
        try {
            $response = $this->http->{$method}($path, [
                'headers'     => $this->headers(),
                'json'        => $body,
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status  = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        throw $this->errorFor($status, $decoded);
    }

    /**
     * DELETE and return the decoded payload.
     *
     * ⚠ `$query` IS WHY A DELETE HERE CAN CARRY A FILTER. An erasure by person or by subject
     * has to say WHICH, and a DELETE body is the one request shape proxies and clients are
     * least consistent about forwarding. The service refuses a collection DELETE with no
     * filter rather than reading it as "everything", so a dropped parameter is a 422 and never
     * a wipe.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function deleteJson(string $path, array $query = []): array
    {
        try {
            $response = $this->http->delete($path, [
                'headers' => $this->headers(),
                'http_errors' => false,
                'query' => $query,
            ]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        throw $this->errorFor($status, $decoded);
    }

    private function get(string $path, array $query = []): array
    {
        try {
            $response = $this->http->get($path, ['headers' => $this->headers(), 'query' => $query]);
        } catch (Throwable $e) {
            throw new AiUnavailableException('ai-service is unreachable: '.$e->getMessage(), previous: $e);
        }

        return json_decode((string) $response->getBody(), true) ?: [];
    }

    /**
     * ⚠ The key goes in a header, never a query string. A key in a URL lands in
     * access logs and Referer headers, and this one opens the estate's provider
     * accounts.
     */
    /**
     * The generic posts that make a model work (research, renders, the anonymizer): the ones a pause stops.
     * ⚠ NOT `conversations/{id}/turns` (removed 1.97.1): appending a turn, and rating one, only STORE it (ai-service's
     * ConversationController::append calls no model itself; the naming it queues for a first question is switched off
     * with `unnamed`, see AiConversations::append). Pausing it made every Porter message a test person sent in a
     * paused walk fail outright, because a product mirrors the message before the turn runs, instead of getting the
     * paused turn's fallback reply. A chat turn that does call a model pauses in chatTurn() itself.
     * ⚠ NOT `render/snapshot` (removed 1.107.2): a browser takes a picture of the product's own page, no model runs and
     * nothing is billed ({@see AiRender}). Paused, it read as "busy, try later", so a test walk waited for a picture that
     * could never come.
     */
    private const PAID_PATHS = '#^api/v1/(research/(run|render|search|fetch)|render/(?!snapshot$)|anonymize$|anonymize/preview$|documents/fillable$|documents/(read|note-draft)$)#';

    /** @var (\Closure(): ?string)|null */
    private static ?\Closure $pausedWhen = null;

    /**
     * Pause paid AI for whatever the product decides (2026-12-04, Portify: a test session, a demo, or a guest watching
     * one, unless the walk declares why it needs AI). The closure answers per call: a reason pauses it, null lets it
     * through. One seam for every paid call, so no caller can forget it. Null clears it.
     *
     * @param  (\Closure(): ?string)|null  $reason
     */
    public static function pauseWhen(?\Closure $reason): void
    {
        self::$pausedWhen = $reason;
    }

    /** @var (\Closure(string, array<string, mixed>): mixed)|null */
    private static ?\Closure $cannedWhen = null;

    /** What a canned answer names as its provider and model, so evidence and logs can tell it from a real one. */
    public const CANNED = 'canned';

    /** The key a chat turn is canned under (1.97.0): a turn has no template key of its own. */
    public const CANNED_CHAT_TASK = 'chat.turn';

    /**
     * Answer a buffered task call with a CANNED result instead of a model (1.94.0, Portify plan walk-bootstrap 09e: a
     * test walk names the reading it needs, so AI-backed states are reachable with models off). The closure gets the
     * task key (a template's key, or a generate call's task) and the request body, and returns the result payload to
     * answer with (what `result` would carry), or null to let the call go on (to the pause, then to the service).
     * Consulted BEFORE the pause on purpose: a canned answer spends nothing. Null clears it.
     *
     * @param  (\Closure(string, array<string, mixed>): mixed)|null  $answer
     */
    public static function cannedWhen(?\Closure $answer): void
    {
        self::$cannedWhen = $answer;
    }

    /** The canned answer for a call that is no task call of its own (1.113.3: a document read), or null. */
    public function cannedAnswer(string $key): mixed
    {
        return $this->cannedFor(['task' => $key], '')?->data;
    }

    /**
     * The canned result for this call, or null. The key is the template's (from a `tasks/{key}/run` path) or the
     * body's task.
     *
     * @param  array<string, mixed>  $body
     */
    private function cannedFor(array $body, string $path): ?AiResult
    {
        if (self::$cannedWhen === null) {
            return null;
        }
        $key = preg_match('#^api/v1/tasks/([^/]+)/run$#', $path, $m) === 1 ? rawurldecode($m[1]) : (string) ($body['task'] ?? '');
        if ($key === '') {
            return null;
        }
        $answer = (self::$cannedWhen)($key, $body);
        if ($answer === null) {
            return null;
        }

        return AiResult::fromArray(['result' => $answer, 'provider' => self::CANNED, 'model' => self::CANNED,
            'attempts' => [['provider' => self::CANNED, 'model' => self::CANNED, 'ok' => true]]]);
    }

    /**
     * A canned answer as stream events (1.97.0): a `stage` naming the canned provider, the text as one `token`, then
     * the terminal event (`final` for a chat turn, `done` for a template stream). The text is a string answer, or the
     * answer's `$field` (a JSON template streams that one field), or its `text`. No `open`: there is no stream to cancel.
     *
     * @return iterable<AiStreamEvent>
     */
    private function cannedEvents(AiResult $canned, ?string $field, bool $chat): iterable
    {
        $data = $canned->data;
        $text = is_string($data) ? $data : (is_array($data) ? (string) ($data[$field ?? 'text'] ?? $data['text'] ?? '') : '');

        yield new AiStreamEvent(AiStreamEvent::STAGE, ['provider' => self::CANNED, 'model' => self::CANNED]);
        if ($text !== '') {
            yield new AiStreamEvent(AiStreamEvent::TOKEN, ['text' => $text]);
        }
        yield $chat
            ? new AiStreamEvent(AiStreamEvent::FINAL, ['text' => $text, 'cards' => is_array($data) ? (array) ($data['cards'] ?? []) : [],
                'provider' => self::CANNED, 'model' => self::CANNED])
            : new AiStreamEvent(AiStreamEvent::DONE, ['text' => $text, 'provider' => self::CANNED, 'model' => self::CANNED]);
    }

    /** Throws before anything is sent when the product has paused AI here. */
    private function guardPaused(): void
    {
        if (($reason = self::pausedReason()) !== null) {
            throw new AiPausedException($reason);
        }
    }

    /** Why the product has paused paid AI for this call, or null (1.106.0: read by {@see AiConversations::append()}). */
    public static function pausedReason(): ?string
    {
        $reason = self::$pausedWhen !== null ? (self::$pausedWhen)() : null;

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->trustKey, 'Accept' => 'application/json'];
    }
}
