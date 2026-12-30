# shirahcan/ai-client

The estate's one door to [`ai-service`](https://github.com/Shirahcan/ai-service): generation,
embeddings, streaming, and web research. Same relationship `shirahcan/auth-service-helper`
has to `auth-service`, and `shirahcan/calendar-client` has to `calendar-service` - the
**service** owns the state, this package owns the calling convention.

> **Renamed from `shirahcan/ai-waterfall` at 1.0.** "Waterfall" named one internal mechanism
> of the service, and the package now also carries research and (next) the assistant harness.
> The old names were removed in 1.17.0; see **Migrating** below.

## ⚠ It holds no provider keys, and must never learn how to

A client that carried its own keys "as a fallback" would recreate the per-product
duplication the whole programme exists to end, and would do it invisibly - working fine
right up until two products were benching the same provider quota separately again.

That is not hypothetical. An audit of this estate on 2026-10-12 found a product that had
never integrated and still kept its own provider keys, so its 429s taught nobody else
anything and its spend appeared in no ledger - and another holding live keys in its own
database behind an admin console that no longer affected what answers a user's question.

⚠ **Which products, and how many keys, is deliberately not written here.** This
repository is public so the deploy boxes can install it; naming a product that currently
has provider keys outside the vault would publish a map of where to look for them. The
detail lives in the private audit (`portify/docs/plans/ai-infra-2026-10-12/01_AUDIT.md`),
and the point survives without it: a client that carries keys is a client nobody can audit.

If the service is unreachable, that is an outage to **report**, not to route around.

## Install: a new product, end to end

Every step below has failed silently on a real product at least once, so the last one checks
the others.

1. `composer require shirahcan/ai-client`
2. On the ai-service box: `php artisan ai:issue-key <product> --label="<product> prod"`, then set
   `AI_SERVICE_URL`, `AI_SERVICE_TRUST_KEY`, `AI_SERVICE_TIMEOUT` (see **Config**).
3. Templates in `resources/ai-tasks/**.md`; mark any that read client documents `sensitive: true`
   (only cleared, no-training credentials serve it).
4. Add **`php artisan ai:tasks-sync`** to the deploy script after `config:cache`, then
   **`php artisan ai:doctor`**. A deploy that edits its own script runs the old copy, so run both
   by hand once.
5. An assistant: `AI_TOOLS_PRODUCT`, `AI_TOOLS_SECRET`, `AI_TOOLS_HOST_URL`, then
   `php artisan ai:tools-register`; compose the shared tools (`set_reminder`,
   `report_answer_gap`) into its catalog. The UI is `@shirahcan/ai-ui`.
6. Knowledge: a Markdown folder and `php artisan ai:knowledge-sync`.
7. Dictation (1.51): `DictationRoutes::mount()` inside the signed-in API group (POST `ai/dictation`), and
   bind `DictationSettings` to the product's DB-backed gate and daily minutes. The browser half is ai-ui's
   composer `dictation` prop (`transcribe` posts each phrase there). The audio is never stored; the minutes
   are per person per day; the usage ledger's task is `<product>.dictation.<surface>`.
8. The conversation list (1.52): `ThreadRoutes::mount('assistant')` inside the signed-in API group (paged,
   pinned, searched, renamed; own rows only), and bind `ThreadIndex` to an `EloquentThreadIndex` naming the
   product's conversation model, its gate and the owner key its threads are filed under in ai-service. The
   browser half is ai-ui's `useAssistantThreads`.

**`php artisan ai:doctor`** checks the key, that the service answers, that every template on
disk is live, and the tool host's credential, and exits non-zero on any failure.

```bash
composer require shirahcan/ai-client
```

The key is minted **by the service**, because the callee owns the key. An unset key throws at
resolution, not at the first call. ⚠ That guard is load-bearing and it is not enough on its own:
**finance-suite ran for weeks on production with no key**, and because its callers catch broadly,
every AI feature it has degraded silently. That is what `ai:doctor` is for.

## Config is three values, deliberately

`base_url`, `trust_key`, `timeout`, in `config/ai-client.php`. **No provider names, no model
ids, no rates.** The moment a product's config names a model, that product has an opinion
about routing and the single source of truth has leaked back out of the service.

⚠ The file is `ai-client.php`, **not** `ai.php`: Portify and MployNow both already have a
`config/ai.php` of their own, and publishing over one would silently replace a product's own
AI config.

## Use

**A prompt lives in a template, never in code.** Write `resources/ai-tasks/<area>/<key>.md`
(front matter `key`, `mode` = text / json / structured, optional `sensitive`, `persona`,
`route_key`, then `## System`, `## Prompt`, and for json/structured `## Schema`), run
`php artisan ai:tasks-sync` on every deploy, and call it by its key with variables only:

```php
$ai = app(AiClient::class);

$r = $ai->runTask('intake.question', ['program' => 'PGWP', 'asked' => 'none']);
$r->array();          // json / structured: the decoded payload
$r->text();           // text mode
$r->provider;         // who actually answered

$ai->embed('knowledge.embed.query', $text)->vector;
```

`generateJson()`, `generateText()` and `generateStructured()` still exist and are
**deprecated for product features** (1.35.0): a prompt in code cannot be edited from the
console, versioned, or evaluated, and every product that started that way had to migrate.

### Research

```php
$out = $ai->research()->search('research.search', 'LMIA advertising window',
    includeDomains: ['canada.ca'], depth: 'advanced');

$page = $ai->research()->fetch($out['results'][0]['url']);   // null if not usable
$page['text'];   // readable text, never HTML
```

⚠ **It searches and fetches; it does not research.** Grounding, synthesis, citation
validation and "is this source good enough to show a client" stay in your product, because
they are judgements about your domain: a regulated immigration answer and a supplier-credit
check have opposite standards for a good source.

⚠ **`fetch()` returns `null` for an unsafe, unreachable, 404 or empty page, and deliberately
does not say which.** A caller that could tell them apart could use the endpoint to map the
estate's internal network from outside. The reason is in the service's log.

⚠ **A search key is a credential**, with `kind = 'search'` on the service, invisible to the
generation walk. Keys live in the vault, not in your `.env`, and the bench is shared - so the
first exhausted search key protects every product.

### Pictures of your own pages: social cards (1.70.0)

```php
$shot = $ai->render()->snapshot('https://portify.shirah.co/share-card/abc', waitFor: '[data-card-ready="true"]');
// 1200x630 under 300 KB by default; PNG when it fits, else JPEG stepped down
if ($shot->ok()) { Storage::put("cards/abc.{$shot->extension()}", $shot->bytes); }
elseif ($shot->retryable()) { /* busy or no browser: keep the last card, try later */ }
else { report($shot->message); /* host_not_registered, not_ready, too_large: fix the setup */ }
```

⚠ **Only your own public hosts are drawn.** An admin registers them once per product:
`$ai->admin()->setPublicHosts('portify', ['portify.shirah.co'])`. A product key cannot point the
service's browser at anyone else's site.

⚠ **Give the page a ready mark.** Without `waitFor`, the picture may catch the page still loading.

### How a link will unfurl: `SharePreviewProbe` (1.70.0)

```php
$report = (new SharePreviewProbe(fn ($url, $ua, $max) => $myGuardedFetch($url, $ua, $max)))->probe($url);
$report['findings'];   // e.g. "The image is 418 KB. WhatsApp drops preview images over about 300 KB..."
```

It reads the page as Facebook, LinkedIn and X do: the share tags, the image (address, status, bytes,
size, ratio) and robots.txt for the image. ⚠ **Your product fetches**, through its own network guard;
the kit has none and returns tag values and findings, never raw HTML.

### A voice, and whose question it was

```php
$ai->withPersona('porter', 'consultant')     // the stored voice, and for whom
   ->withCorrelation(['_key' => 'case:9e3f', 'user_id' => $id])
   ->generateJson('chat.answer', $system, $prompt);

$ai->personas()->publish('porter', 'Porter', '<the writing rules>', 'consultant');
$ai->personas()->all();                      // every version, newest first
$ai->personas()->rollBackTo($id);
```

⚠ **The caller NAMES the voice; the service OWNS the text.** The product knows which
assistant is talking and to which role; the service holds the words so the person who
owns them can edit them instead of waiting for a deploy.

⚠ **Set the audience wherever the voice genuinely differs by role.** Role-blind persona
is the recurring defect: a practising consultant was told *"I am software, not a person,
and not your consultant"* - correct for a client, wrong for the professional who IS the
consultant.

⚠ **Do not set a persona on an extraction or a classification.** Those want a
machine-readable answer; house style there buys nothing and costs tokens on every call.

⚠ **The correlation bag is IDENTIFIERS, not content.** The service caps it at ten keys
of eighty characters and REFUSES anything longer rather than truncating, because a
silently shortened identifier is a wrong identifier. It exists because the usage table
could not say whose question a row was, which is why Portify kept a second ledger with
its own cost calculator and its own copy of the rate table.

⚠ **`withBudget`, `withCorrelation` and `withPersona` all CLONE.** The client is a
singleton: mutating in place would put one user's correlation, or one audience's voice,
into the next request handled by the same worker.

## An assistant: `$ai->assistant()`

```php
$catalog = new ToolCatalog([new AtlasQueryTool, new DraftEmailTool]);

$answer = $ai->assistant('porter', 'consultant', 'You help a Canadian immigration consultant.')
    ->withTools($catalog)
    ->as($user)                      // every authorize() sees this
    ->withKnowledge('consultant')    // ground the turn in the index
    ->ask('what is outstanding on the Garcia file?');

$answer->text;          $answer->toolsUsed();      // ['atlas_query']
$answer->exhausted;     $answer->refusedTools();

foreach ($ai->assistant('porter', 'client')->withTools($catalog)->as($user)->stream($question) as $event) {
    if ($event->type === AiStreamEvent::TOKEN)   { echo $event->text(); }
    if ($event->type === AiStreamEvent::DISCARD) { /* un-paint everything so far */ }
}
```

A tool is four methods:

```php
class AtlasQueryTool implements ToolContract
{
    public function name(): string { return 'atlas_query'; }
    public function description(): string { return 'Read the asker's own cases, clients and payments.'; }
    public function schema(): array { return ['type' => 'object', 'properties' => [...]]; }
    public function authorize(mixed $viewer, array $args): bool { return $viewer->canSee($args['case_id'] ?? null); }
    public function run(array $args): mixed { return Atlas::query($args); }
}
```

⚠ **The loop and the tools run in YOUR process, never in ai-service.** The service decides
what to do next; your product decides whether this viewer may do it, and then does it. The
alternative - the service driving the loop and calling back - is the tidier diagram and the
wrong trade: it would give the box that holds every AI provider key in the estate the
ability to act **as a user** inside every product, and would give your permission model two
enforcers.

⚠ **`authorize()` runs on EVERY step, with the actual arguments.** A loop can revisit a
tool asking about a different case, and a check made once against the first arguments is
not a check. A refused tool is never executed, and the model is told so it can answer
without it - asserted, including the case where it asks twice with different arguments.

⚠ **Every tool is DESCRIBED to the model, including ones the viewer cannot use.** A model
that cannot see a tool cannot say "you would need X for that". Describing grants nothing;
execution is where the refusal lives.

⚠ **Read `exhausted`.** True means the loop ran out of steps or time, and `text` is then
EMPTY on purpose - the model never decided to say anything, and presenting its last
mid-thought as an answer is how an assistant states half a fact confidently. Run your
deterministic path instead.

⚠ **What a streamed turn costs**, because the three paths differ:

| path | model calls | streamed by the provider |
|---|---|---|
| no tools registered | 1 | yes |
| tools, none needed | 1 | no - the planner's text is replayed as tokens |
| tools, some used | 2 + steps | yes, written from the tool results |

The middle row replays rather than paying twice: the planner already wrote the answer and
there is no new evidence a second call could write from. A replayed stream has **no stream
id**, because there is nothing to cancel.

⚠ **The persona is NAMED here and OWNED by the service.** Pass the key and the audience;
the words come from the persona registry at the service's own choke point, so changing how
an assistant sounds is a row, not a deploy.

## A chat turn: `$ai->chatTurn()` (1.27.0)

ai-service runs the whole turn: one tool-using loop on Claude, streamed. The
product sends who is asking and a short-lived token for its own tools; the
service calls those tools back (`GET /api/ai-tools/manifest`,
`POST /api/ai-tools/{name}`), signed.

```php
use Shirahcan\AiClient\Chat\ChatTurnInput;

$result = $ai->chatTurn(new ChatTurnInput(
    message: $text, audience: 'consultant', pageRoute: '/consultant/dashboard',
    memoryRef: 'user:'.$user->id, toolToken: $token, persona: 'porter',
), function (AiStreamEvent $e) {
    // token -> append; discard -> un-paint this step; tool -> status line; card -> render
});

$result->text; $result->cards; // cards are proposals: nothing has been executed
```

Verify every tool call with the shared verifier, never a hand-rolled compare:

```php
ToolRequestVerifier::verify($request->header('X-Ai-Timestamp'),
    $request->header('X-Ai-Signature'), $request->getContent(), $secret);
```

Tests: `FakeAiClient::queueChatAnswer($text, $cards)` or `queueChatTurn($events)`.

### A slow tool: defer, resume, push (1.28.0)

A tool whose work takes too long for the turn answers
`{ok: true, result: {status: "deferred", ticket, label, note}}` and hands the work to
the product's own job. The turn ends honestly ("still working") with
`$result->deferred = [['ticket' => ..., 'label' => ...]]`; put that on the message so
the shared panel (`@shirahcan/ai-ui`) shows a "still working" row and listens.

When the job finishes:

```php
$final = $ai->continueTurn($ticket, $toolOutcome, $freshToolToken); // null = expired: post your own answer
// write the message (mark it as resolving $ticket), then push it to the open panel:
$ai->publishChatEvent($conversationId, 'turn', ['message' => $message->toArray()]);
```

The panel's events line is the product's own route, proxying
`$ai->chatEvents($channel, $after, fn (int $id, string $type, array $data) => ..., $wait)`
behind the product's auth and ownership check.

Tests: `FakeAiClient::queueContinue($ticket, $text, $cards)`; `$fake->continued`, `$fake->published`.

### The tool host kit (1.29.0)

A product writes ONE class, its catalog, and gets the whole host:

```php
// AppServiceProvider::register()
$this->app->bind(ToolCatalog::class, MyToolCatalog::class);       // definitions(audience), run(name, input, ToolActor), actorExists(actor)
$this->app->bind(ChatChannelGuard::class, MyChannelGuard::class);  // enabled(), channelFor(request, conversationId)

// routes/api.php
ToolRoutes::host();                                                // ai-tools/manifest + ai-tools/{name}, signed, throttled per token
Route::middleware('auth:...')->group(fn () => ToolRoutes::chatEvents('assistant/conversations'));

// per turn
$token = ToolToken::issue(new ToolActor(userId: $id, audience: 'consultant', route: $route, conversationId: $thread));
```

Config `ai-client.tools.product|secret|host_url` (`AI_TOOLS_PRODUCT`, `AI_TOOLS_SECRET`,
`AI_TOOLS_HOST_URL`); `php artisan ai:tools-register [--generate]` writes the host row.

### Tasks from templates (1.30.0)

A product's single-shot task is a Markdown file (`resources/ai-tasks/**.md`: front matter
`key`, `mode`, `required_keys`, `sensitive`, `route_key`, `persona`; then `## System`, `## Prompt`,
optional `## Schema`). `php artisan ai:tasks-sync` publishes them (a new version only when one
changed); then the product sends variables only:

```php
$result = $ai->withCorrelation(['_key' => 'case:'.$id])->runTask('translate.message', ['target' => 'fr', 'text' => $text]);
```

A missing variable is refused before any spend. Tests: `FakeAiClient::queue(...)` serves `runTask()` too.

### The eval runner (1.31.0)

`php artisan ai:eval [--only=ids|audience] [--file=] [--out=]` runs a product's eval set through
its real chat path and scores every reply (`must_mention`, `must_not_mention`, `kind`, `refuses`,
plus the set's `forbid_for_audiences`). The product binds one `Laravel\Eval\EvalDriver`
(`answer(item, set)`: who asks, from which page). Never runs in production.

### Shared tools (1.32.0)

Tools every product's assistant offers the SAME way (`Laravel\Tools\Standard`): one name, one
schema, one confirm card. First: `set_reminder` (`body`, `remind_at` ISO 8601 with offset) ->
the standard `action_confirm` card `@shirahcan/ai-ui` draws. A product writes only a
`ReminderAdapter` (which audiences, which of its confirm actions saves it, which zone) and composes
`new StandardToolbox(new SetReminderTool($adapter))` into its catalog.

### Reporting what the assistant could not answer (1.35.0)

`report_answer_gap` (`Laravel\Tools\Standard\ReportAnswerGapTool`, no adapter, every audience):
the model calls it when it can answer none or only part of a question (`coverage` none / partial,
`missing` in a few words). It leaves an `answer_gap` card on the turn that the product reads with
`AnswerGap::find($result->cards)` and removes with `AnswerGap::strip()` before rendering.

⚠ "A tool ran" is not "it was answered". Portify's gap miner went blind for days because a turn
that called any tool was recorded as grounded, including "I couldn't find a breakdown by role".

### Looking up one named record (1.36.0)

`find_record` (`Laravel\Tools\Standard\FindRecordTool`): "tell me everything about Maria Garcia",
"who is Acme Ltd". A product writes one `RecordFinder` (which audiences; `find($query, $actor)`
returning `matches` by kind plus optional `profiles`, searched exactly as its own search box would
for that actor) and adds `new FindRecordTool($finder)` to its toolbox. The kit adds a ready-made
markdown `link` to every row carrying a `url` (or a person's `page`), and never lets a miss or a
failure be read as "this person does not exist".

⚠ Without it a product's data tools answer questions about SETS of records only: Portify told an
admin a listed user did not exist after searching field names for her name.

### The data engine: the Atlas (1.47.0)

"How many roles are open?", "payments last week by currency", "which candidates have waited longest":
questions about SETS of records, answered by a safe SELECT the model plans and the kit validates. Was
Portify's Porter Atlas; moved here so every product's assistant runs on one engine.

- **Describe your records.** One `Laravel\Atlas\EntityProvider` per record type returning an
  `AtlasEntity`: dimensions (fields, with `sensitive` and per-field `permission`), metrics (count, sum),
  relations, a ROW SCOPE per audience (`fn (Builder $q, $user)`: a self-limited audience sees only its
  own rows), deep links and sample questions. The model only ever names keys; it never writes SQL.
- **Register them.** Subclass `Laravel\Atlas\AtlasRegistry`: `defaultProviders()` returns your list,
  `defaultAccess()` your `AtlasAccess` (does this user hold this permission?). Bind the kit class to
  your subclass. ⚠ The kit's default access grants NOTHING: forget it and permissioned data hides.
- **Offer the tools.** `Laravel\Atlas\DataTools` serves `search_data_schema`, `describe_data_entity`,
  `list_data_values` and `run_data_query` (the last draws a `data_table` card). Bind a
  `DataToolWords` with your own examples ("LMIA" for Portify, "shortlisted" for MployNow).
- **Optional.** Bind `Laravel\Atlas\Query\QueryAudit` to record what was looked up (keys only, never a
  filter value). `Time\ViewerTime` writes every date in the asker's zone, named.
- **An audience's own words (1.48.0).** `AtlasEntity::$audienceNames`: Portify's `case` is "Role / roles"
  for an employer. The schema search finds the type and its fields in those words.

⚠ Fix what the tools RETURN before adding a prompt rule. A model told "never count a list yourself" still
counted, wrongly; a fact that states its own counts was right first time.

### Knowledge that cannot go stale (1.50.0)

`ai:knowledge-sync` is one step for every product:

- **Dark features.** Bind `Laravel\Knowledge\KnowledgeGates`. An entry with `requires_gates` whose switch is
  off is sent `unpublished`, with the reason, and goes live on the next sync after the flip. Unknown key,
  or no binding: held back, so a typo never publishes a dark feature.
- **Other entries.** Tag a `Laravel\Knowledge\KnowledgeSource` with `ai-client.knowledge.sources` for what is
  not a file (entries an admin wrote, entries generated from code). The retire step keeps them.
- **The build.** `use Laravel\Knowledge\ChecksKnowledgeCorpus` in a test: every route, tool and switch an
  entry names must exist, no regulated entry may be past its expiry, every audience must be real.

### The plumbing kit (1.34.0)

The four things every product's assistant used to write for itself:

- **Threads.** `Laravel\Conversations\OwnedThreads` for a product that keeps NO local copy
  (record / list / read / erase / rate, with ownership checked on every call and the owner a hash:
  `OwnedThreads::ownerRef('operator', $email)`). `Laravel\Conversations\RowMirror` for a product that
  keeps its own rows and mirrors them (thread / turn, idempotent on `client_ref`, ids written back
  quietly and without timestamps).
- **Knowledge.** `Laravel\Knowledge\KnowledgeCorpus` reads a folder of Markdown with YAML front
  matter (a regulated entry must expire; two files cannot share a slug); `php artisan
  ai:knowledge-sync [--path=] [--dry-run]` publishes it and retires deleted files, and never retires
  from an empty read. Extra front-matter keys come back under `meta` for a product's own rules.
- **Memory.** `Laravel\Memory\HeldMemory`: one read per request, an unreachable service reads empty
  with `lastReadFailed()`, writes throw.
- **Feedback.** `Laravel\Conversations\TurnFeedback`: the service's reasons and the voter refs
  (a guest's token is hashed, never stored).

## Knowledge: `$ai->knowledge()`

```php
foreach ($entries->chunk(50) as $batch) {
    $ai->knowledge()->sync($batch->map(fn ($e) => [
        'slug'     => $e->slug,
        'text'     => $e->embeddableText(),
        'audience' => $e->audience,          // null = every audience
    ])->all());
}

$ai->knowledge()->retire($everySlugYouStillPublish);   // once, at the end

$hits = $ai->knowledge()->retrieve('how do I reset my password', 'client');
$hits['matches'][0]['slug'];
$hits['index_stale'];                                   // read this
```

⚠ **The AUTHORITY stays in your product; only the INDEX lives here.** What is true -
and whether an entry still names a route or a tool that exists - belongs where your own
tests can fail on it. A corpus whose staleness nobody can test is how a stale government
fee becomes a confident lie, and one cost $1,000 a position. If the only copy of an entry
is in the service, nothing can test it any more.

⚠ **Vectors live beside the model that made them, and that is the whole reason this
endpoint exists.** A query embedded by one model and scored against chunks built by
another returns confident nonsense with **no error**. Every chunk records its model,
nothing is scored across models, and a reply that could score nothing says
`index_stale: true` instead of returning an innocent empty list.

⚠ **`audience` is a HARD FILTER, and `null` means the audience-blind entries ONLY.** Not
everything. The recurring defect: a practising consultant asked how to set up instalments
for a client and was told to "ask your consultant" - she IS the consultant - because one
entry served every audience.

⚠ **Sync often; it is cheap.** The service skips by checksum, so re-sending an unchanged
corpus costs one request and no provider calls, and an identical body of text is embedded
once and reused across an entry's audiences. What it will not skip is text whose embedding
model has changed.

⚠ **`retire()` takes what should REMAIN, not what to delete**, because a delete-list
silently keeps whatever a crashed sync forgot to mention. An empty list is refused unless
you confirm it: "this product publishes nothing" and "the sync crashed before collecting
the slugs" are the same request on the wire, and one of them wipes a working index.

⚠ **`retrieve()` THROWS when the query cannot be embedded.** Catch it and fall back to
your own lexical path - semantic retrieval is an enhancement, and an empty result would be
indistinguishable from "nothing matched".

## Conversations: `$ai->conversations()`

```php
$thread = $ai->conversations()->start(
    ownerRef: (string) $user->id,          // YOUR id for them, never a name or an email
    audience: 'consultant',
    subjectRef: (string) $case->id,        // YOUR id for what it is about
    clientRef: (string) $row->id,          // YOUR id for the thread - makes a retry safe
);

$ai->conversations()->append($thread->id, ConversationTurn::ROLE_USER, $question, clientRef: $messageId);
$ai->conversations()->append($thread->id, ConversationTurn::ROLE_ASSISTANT, $answer->text,
    structured: $answer->fields, refused: $answer->declined);

$page = $ai->conversations()->read($thread->id);            // newest page first
$threads = $ai->conversations()->forOwner((string) $user->id);   // summaries only

$ai->conversations()->eraseForOwner((string) $user->id);    // "forget me"
$ai->conversations()->eraseForSubject((string) $case->id);  // "forget this matter"
```

⚠ **The service holds the transcript and CANNOT identify the person.** `ownerRef` is your
own id and nothing in the service can map it to a human. What is centralised is the text,
not the identity - so **authorisation stays yours**: the trust key proves which PRODUCT is
calling, never which person. Decide who may read a thread exactly as you decide who may
read a case, before you call.

⚠ **This is a STORE, not a cache**, and that is the opposite of `knowledge()`. Here the
service IS the authority. It is the estate's own pattern, proven in calendar-service and
video-service, and `Meeting.php` says so in its own docblock: the product keeps its own
foreign keys and the thread's id, and hydrates the rest.

⚠ **Pass a `clientRef` on every write.** A loopback call can still time out AFTER the
service has committed; your retry then writes a second copy, and nothing raises an error
because both writes succeeded. The person sees their own question twice in their own
history, or a blank thread nobody started appears in their list.

⚠ **A turn needs prose OR structure, and `structured` stays structured.** A `ReeveAnswer`
holds six fields whose separation is a safety control - a ledger figure and a regulation
must never share a paragraph - so do not flatten them to display them.

⚠ **A refusal is a turn, not an error.** It arrives as a 200 and belongs in the
transcript. In clear, it is the most useful aggregate the service holds.

⚠ **Pass `grounded` and `provenanceClass` on every assistant reply.** They are in clear, so
they are the only part of a reply that can still be GROUPED once the bodies are ciphertext -
and `stats()` reports them per audience, which is where a self-reflect backlog comes from.
Leave them `null` on a person's question and on a reply that genuinely says nothing about
where it came from: **a reply that said nothing is not an ungrounded reply**, and folding
those in makes an assistant that reports nothing look like one that grounds nothing. A
`false` is a value and is sent; only `null` means "nothing to say".

⚠ **Retention is per (product, audience), and most specific wins.** Set it from the admin
surface: `PUT /v1/admin/retention` with a `product` (and optionally an `audience`) and
`days`. Portify needs it because it owes three different promises - 30 days to a visitor on
its own site, 14 to a visitor on a consultant's site, and for ever to anybody signed in - and
a single per-product number would either delete a client's history or keep an anonymous
visitor's for a year.

⚠ **Pages walk BACKWARDS with `nextBefore`, and you never build a cursor.** An
unrecognised one is refused rather than quietly restarting, because a silent restart is how
a paging loop runs for ever while every response looks valid.

⚠ **A thread WILL be gone one day.** Retention erases on a schedule and an erasure erases
on request, so `byIds()` can return fewer threads than you asked for. That absence is the
answer, not a failure - render it. `FakeAiConversations::pretendRetentionErased()` exists
so you can reach that branch in a test.

### The held pattern: `HeldInAiService`

```php
class AssistantConversation extends Model
{
    use HeldInAiService;

    protected static function aiConversationSubject(): string
    {
        return PorterThreadSubject::class;   // implements HeldConversationSubject
    }
}
```

Loading a collection hydrates `title`, `turn_count` and `last_turn_at` from the service in
**one** call, so they really are the model's attributes and `isDirty()`, `getOriginal()` and
`wasChanged()` still mean what they always meant. Held columns are never written to your
table, and a dirty held attribute is sent to the service FIRST - a refusal means nothing
changed.

⚠ **Only the SUMMARY SCALARS are held, never the turns**, and this is the one way it
differs from `HeldInCalendarService`. A booking's held facts are a few scalars on one row;
a conversation's are a LIST that grows, so hydrating turns per row would be N requests of M
turns. Read turns with `read()`, for the one thread on screen.

⚠ **Writing a DERIVED held attribute throws.** `turn_count` and `last_turn_at` are counted
from the turns by the service. Dropping such a write quietly is what `Meeting` did over its
booking: the change went nowhere and nothing said so.

⚠ **`cursor()` and raw `DB::table()` reads BYPASS hydration**, because no collection is
built. When you sweep a product after a cutover, that is what you are looking for.

## The vault: `$ai->admin()`

```php
$vault = $ai->admin();                       // needs AI_SERVICE_ADMIN_KEY

$vault->credentials();                       // configuration, never a key
$vault->saveCredential([...]);               // same (provider,label) ROTATES
$vault->updateCredential($id, ['enabled' => false]);
$vault->clearSensitive($id, 'owner@shirah.co');

$vault->budgets();                           // every product, armed or not
$vault->setBudget('portify', 20_000_000, 50_000_000, 'owner@shirah.co');

$vault->killSwitch();
$vault->stop('global', 'owner@shirah.co', 'a key leaked');

$vault->trustKeys();
$vault->issueTrustKey('finance', 'owner@shirah.co');   // key_shown_once
```

⚠ **It uses a SEPARATE key, and that separation is the safety model.**
`AI_SERVICE_ADMIN_KEY`, minted with `php artisan ai:issue-key <product> --admin`, is
not `AI_SERVICE_TRUST_KEY`. The trust key travels on every generation call this product
makes, so it is the one most likely to leak - one already did, into a chat transcript,
on 2026-10-12. Behind the trust key these methods would make four plaintext `.env` lines
on one box into four estate-wide root keys. The package refuses to boot if the two
values are the same.

⚠ **A key goes in and never comes back out.** No method here returns an `api_key`, in
any form. `key_fingerprint` is 8 hex characters of a one-way hash - it answers "did my
rotation land" and shares none of the secret, which a `sk-...4f2a` mask does not.

⚠ **This surface cannot mint an ADMIN key.** Everything else a leaked admin key could
do is undone by rotating it; a second admin key it minted for itself would survive the
rotation and nothing in a key listing would look wrong about it. Admin keys come from
the artisan command, over SSH, only.

⚠ **No admin key THROWS, and not as an AI failure.**
`AdminNotConfiguredException` is a `RuntimeException`, deliberately: every product
catches the AI exceptions to degrade, and degrading here means a console that shows
empty screens while an operator concludes the vault is empty.

⚠ **Read `armed` on a budget and both flags on a kill switch.** `ai_budget_limits` was
empty on production, so the hard cap could never fire for anybody - and "no cap" is
indistinguishable from "a generous cap" from a product's side. Likewise `stopped` is a
product's own switch while `refusing` is what the generation path gets, which is also
true under a global stop; collapse them and resuming one product appears to do nothing.

## A console for a studio surface (1.58.0)

A Claude Code style session on ONE subject (a page, a component, a template): the person's asks, the
assistant's steps, thinking, replies and outcomes, kept in ai-service as conversations on the `terminal`
channel (never listed in the chat panel), with `/clear`, `/compact`, `/context`, `/resume`, `/rewind` and a
shared brief. The UI is `@shirahcan/ai-ui/terminal` (`AssistantTerminal`).

1. Bind what the console works on: `$this->app->bind(TerminalSubject::class, MySubject::class);`
   (`ref()` returns null for anything the person may not edit, so every route answers 404).
2. Mount the routes in the authenticated group: `TerminalRoutes::mount('console');`. A product with SEVERAL console surfaces in different areas (1.72.0) mounts each with its own subject class and name: `TerminalRoutes::mount('console', EmailTemplateConsoleSubject::class, 'email')` (routes `assistant.terminal.email.*`); that surface's `ConsoleAsk` subclass overrides `subject()`.
3. In the product's own ask route: `TerminalSessions::appendAsk()` before the work, build the prompt with
   `SessionWindow::build()` (brief, summary, nearby lines, the last pairs verbatim with replies, steps and
   outcomes), run `SessionCompactor::compact()` first when `SessionWindow::needsCompaction()`, and record
   the answer with `TerminalSessions::appendAnswer()` (failures too).
4. Thinking mode: `runTaskStream(..., reasoning: true)` streams the model's reasoning as `reasoning`
   events (`AiStreamEvent::reasoning()`); without it a stream is exactly as before.

A document's SHARE CARD is its own console subject (1.73.0, shared program E4c): extend `CardSubject` (the product
says only who may open which document's card, the document's name, the card as it is now, its budget and its
describer; the ref is `{kind}:{id}`, the header reads "{document}: share card") and `CardConsoleAsk` (the outcome of
a card Build is read for you: a refused card is an answer, never a change; the Build's notes reach the session as
findings). The Build is pml-kit's `Card\CardBuild` with ai-service's `shared.pml.card` and `Card\CardSpec::describe()`.

What became of an answer's PROPOSAL CARD lives on its turn (1.74.0, shared Studio P4a1): `PUT .../sessions/{session}/turns/{turn}/card-state`
with `card` = `done` (applied) or `cancelled` (dismissed) and an optional `summary`, through `TerminalSessions::decide()`.
It is written with the SAME keys a Porter chat card keeps on its ai-service turn (`card`, `summary`, `at`), so a chat
card and a console proposal can never disagree about "decided", and every turn the console reads back carries
`card_state` (null while undecided), so a reload or another device shows the card as it was left. Only an assistant
turn of that subject's session can be decided, and only once (409). The product applies the proposal itself first;
the route only records what became of the card.

`/compact` runs ai-service's shared prompt `shared.terminal.compact`; no product template is needed.
The recap a person sees on coming back (`POST .../sessions/{session}/recap`, `away_minutes`, 1.60.0) runs `shared.terminal.recap` through `SessionRecap`: ONE short first-person paragraph (1.75.0, as Claude Code writes it: where the session stands, then "Next, ..."; several lines from the model or from an older kept recap are joined), kept on the session per last turn (a second return with nothing new is free). It answers `recap: null, unavailable: true` when it cannot be written, so the panel keeps its own recap and never shows an error for something the person did not ask for by name.

A run that SAVES the subject's details (a post's summary, a template part's count) says which in `data.details` (the details panel's names); `ConsoleAsk` copies them onto the answer's `outcome.details` (1.75.0) and the panel draws "Updated: Summary" instead of "Nothing changed". `changed` stays false: a rewind restores the design only.

What a session has cost (`GET .../sessions/{session}/usage`, 1.62.0) is read from ai-service, the one authority on AI cost: every call made for the session carries `SessionUsage::tag($client, $session, $level)` (correlation key `SessionUsage::key()`), the kit's own recap and summary included, and `SessionUsage::of()` sums them per LEVEL (never the model). A product tags its own console calls with the same function. The person's own commands (saved asks, `GET`/`PUT .../commands`, 1.62.0) live with their space in ai-service (`AiSpaces::commands()` / `saveCommands()`), never in its memory.

### Level, effort and output size per call (1.59.0)

```php
$ai->withLevel('expert')      // normal | pro | expert: the level's models first, each lower level's after
   ->withEffort('high')       // low | medium | high, as each provider takes it
   ->withMaxOutput(12000)     // output tokens for THIS call; wins over the template's `max_output_tokens:`
   ->runTask('mira.read', $vars);
```

- A level never fails a call: Expert with no Opus key is answered by Pro, then by the ordinary ladder.
  The models behind each level are an admin's routes (`_level:pro`, `_level:expert`) on Task routing.
- The answer says which level answered (`AiResult::$level`, `AiStreamEvent::servedLevel()`) and whether
  it stopped at its output ceiling (`AiResult::$cutOff`, `AiStreamEvent::cutOff()`); ai-service records
  cut answers in `ai_usage.cut_off`.
- A template can carry its own `max_output_tokens:` in front matter (synced), and an admin can change it
  on the vault console without a deploy.
- Unset, every request is exactly what it was. Needs ai-service with the same release (2026-11-09).

The console keeps the assistant's thinking whole (up to 20,000 characters) and step details up to 2,000,
line breaks and all, for the UI to fold; `appendAnswer()` takes `level`, `served_level`, `effort`,
`findings`, `questions`, `ideas` and `recommendation` in `$refs`, `appendAsk()` takes `answers`.
`SessionWindow` hands findings to the next ask and leaves the thinking out.

## The assistant panel on spaces (1.57.0)

One shared panel for every product (owner 2026-11-08). ai-service holds a **space** per person (or
guest) per audience for the product's assistant, made on first use; conversations, memory ("What
{assistant} knows about you"), the up-arrow ring, the conversation to reopen and suggested questions
all hang off it. A product adopts it in four steps:

1. **Name the assistant** (`AI_ASSISTANT=porter`, published with `ai:assistant-sync`).
2. **Bind who the person is**: `Laravel\Spaces\SpaceOwner::for(Request): ?SpaceKey`
   (`SpaceKey::user($ref, $audience)` or `SpaceKey::guest($token)`). Read the SESSION only; this is the
   whole of person-level isolation. Bind `SpaceSettings` to your DB gate (fallback
   `ai-client.spaces.enabled`).
3. **Bind what a turn does**: `Laravel\Spaces\Turns\TurnRunner` (validate, opening stages, run, cancel,
   failure sentence). Optionally bind `SpaceMessages` to keep your own message shape.
   - **Deleting a conversation (1.105):** ai-service erases the words and the kit then fires
     `Laravel\Spaces\ConversationErased` (space id, thread id). If your product keeps anything for a
     thread (uploaded files, a row of its own), **listen and remove it**; nothing else will.
   - **The page (1.61):** the kit validates the panel's `page_context` (route, entity) and
     `client_timezone` itself and adds them to `run()`'s `$data`; read them with
     `TurnPage::from($data)` and pass `->route` as `ChatTurnInput::$pageRoute`. Left out, the engine is
     told every page is "/" (Mira told an admin to look "at /", 2026-11-09).
   - **Follow-ups (1.61):** the engine writes every assistant's suggested next steps; put them on your
     message with `$result->followUpsMeta($meta)` (`meta.follow_ups`, which the panel draws as buttons
     under the latest answer and keeps on reopen). `$result->followUps()` is the plain list.
4. **Mount the routes** in your authenticated group, and mount ai-ui's `AssistantSpacePanel` with
   `createAssistantSpaceClient({ base, fetcher })`:

```php
Route::prefix('assistant')->group(fn () => \Shirahcan\AiClient\Laravel\Spaces\Routes\AssistantRoutes::mount('space'));
```

Routes (`assistant.space.*`): `chat/stream` + cancel, `threads` (list, search, rename/pin),
`conversations/{id}` (read, erase), feedback, card-state, `active-conversation`, `input-history`,
`memory`, `prompts`. Off = 404; ai-service down = 503; a refusal keeps the service's own sentence.
Tests: `FakeAiClient::spaces()` is an in-memory `FakeAiSpaces` (`$suggested` sets the prompts).

## Site management: the AI console in one line (1.37.0)

Every product's admin gets the same AI console (usage and trends, prompt templates, voice,
knowledge, feedback, its own AI switch and cap; estate-wide controls when it holds the admin key).
The screens are `@shirahcan/ai-ui/console`; the backend is one line inside the product's ADMIN
auth group:

```php
use Shirahcan\AiClient\Laravel\Console\ConsoleRoutes;

Route::middleware(['auth:api', 'can:manage-ai'])->group(fn () => ConsoleRoutes::mount('admin/ai-console'));
```

- A whitelist (`ConsoleRoutes::TABLE`), never a pass-through: transcripts and memory are not reachable.
- The actor on every write (`by`, `updated_by`, `set_by`, `author`) is the signed-in user, overwritten
  server-side. Set `ai-client.console.actor` to an invokable class to name people differently.
- Estate rows (`estate`, `vault/*`, `shared-tasks/*`) need `AI_SERVICE_ADMIN_KEY`; without it they
  answer 403 `admin_not_configured` and the UI shows them read-only.
- The service's own 4xx (a template lint message) passes through; a 5xx is `report()`ed and returned plain.

1.38.0 adds, with no change in the product:
- `?as_product=<key>` on any row: the admin key reads or edits ANOTHER product's prompts, voice,
  knowledge and feedback (the product picker). Without the admin key it is a 403 here, and the
  service refuses a product key that names another product.
- `products` (admin): the products the picker offers, own product first.
- `assist`: "Ask the assistant" rewrites a prompt or a voice and returns a suggestion; nothing is saved.
- `tasks/{key}/revert`: a template goes back to its file's words, and syncs follow the file again.

## Each document's language: the shared store (1.100.0)

One store for every product (owner 2026-12-21: "this is shared infra"), so Portify and MployNow never each grow a
language column per document table. The kit owns the table, the detect job and the backfill; a product only binds a
`DocumentLanguageSource` (how to fetch a file by its ref, and which refs it holds).

```bash
php artisan vendor:publish --tag=ai-client-document-languages && php artisan migrate
```

```php
$this->app->bind(DocumentLanguageSource::class, MyDocumentSource::class);

$languages = app(DocumentLanguages::class);
$languages->remember($ref, $read['language'], 0.9);   // the product's own upload AI read already told it: no 2nd call
DetectDocumentLanguageJob::dispatch($ref);             // any other upload: ai-service checks it (AI only for scans)
$languages->forget($ref);                              // the file was replaced
$languages->for($ref)?->differsFrom('en');             // offer "View in English"
```

- No row means "not checked", never English: an unchecked document offers nothing.
- The job hands the check to ai-service and polls it by re-queueing itself every 20 s (`document_languages.polls`).
  Set `AI_DOCUMENT_LANGUAGES_QUEUE` to a queue the product's workers already consume.
- Backfill, once per product as a post-deploy play: `php artisan ai:documents-detect-language {--dry-run} {--chunk=200}
  {--limit=0}`. Idempotent: ready and freshly queued documents are skipped; a file that failed `max_attempts` times is
  left alone.
- `--text-before="2026-12-23 03:16"` (1.107.3, UTC) checks again ONLY what was told from a document's own text before
  that time: until then the detector read only the first 80 characters. No AI is used (unchecked documents, whose scans
  would cost a read, are left alone); a person's answer, an AI read and a scan
  are never touched, and a second run queues nothing. `--dry-run` counts them first.

### Viewing a document in the reader's language: `TranslatedViews` (1.101.0)

The same four steps for every product; the product keeps only who may see the document, and the route.

```php
$views = app(TranslatedViews::class);
$views->offer($ref, 'en');   // ['offer' => view|check|checking|none, 'language' => 'fr']
$views->check($ref);         // the reader asked to check a document never checked: queues the shared job
$views->start($ref, 'en');   // DocumentTranslation; a second click polls, it never translates twice
$views->file($ref, 'en');    // the translated PDF pages, or null while nothing is ready
```

- A scan comes back in a clean template. Set `ai-client.document_languages.scans_keep_their_look` (1.112.0) and it comes
  back drawn again as the page it is: one vision call a page instead of one for the file, with photographs, stamps and
  signatures left as empty frames. `translate(..., keepLook: true)` and the anonymizer policy's `rewriteAs: page` ask
  for the same thing directly.
- ⚠ A WORKING translation, never a certified one: label it on screen and never let it be attached to a submission.
- ai-service keeps the result against the file's content hash; a lost entry re-uploads and gets it at once.

### Text cleaned by the anonymizer's rules (1.145.0)

`Redaction\TextAnonymizer` takes personal details out of text a product already holds, with the same policy, detectors and
tidying as `anonymizer()` uses on a file, so a resume's pages and its text never disagree. No AI, no network: call it in a request.

```php
$clean = (new TextAnonymizer)->text($resume, ['preset' => 'resume_standard', 'customDenyList' => $deny], ['full_name' => $name]);
$clean->text; $clean->found;   // [{type, original, replacement, action}]
```

- It cannot know a name nobody told it. `documents()->privateDetails($words)` (two model calls, from a job) lists the
  employers, people and addresses in a resume with what to write instead; pass its `denyList()` to the file AND the text.
- ⚠ ONE COPY OF THE RULES: ai-service runs these classes for files. After changing one, move ai-service's pin of this
  package and bump `AnonymizeController::CACHE_VERSION`. The tidying is also in Python there (`ops/anonymizer/cleanup.py`,
  for the page patchers): `tests/fixtures/redaction_cleanup.json` holds its answers and keeps the two alike.

### "View in ..." with corrections and reports (1.107.0)

One viewer for every product: `@shirahcan/ai-ui/documents` draws exactly what `state()` returns.

```php
$likely = [$user->language, ...Languages::fromHeader($request->header('Accept-Language'))];
$views->state($ref, $readerId, $likely, $target);      // this document is in ..., view in ..., where the translation stands
$views->choose($ref, $readerId, 'es');                 // starts it, and remembers Spanish as this reader's language
$views->correctLanguage($ref, 'pt', $readerId);        // "it is Portuguese": stands over any later check
$views->passages($ref, 'es');                          // [{original, text, corrected}]
$views->correctPassage($ref, 'es', $original, $text, $readerId);   // laid out again, NO AI
$views->undoPassage($ref, 'es', $original);
$views->report($ref, 'es', 'The dates are wrong', $readerId);      // fires TranslationReported: listen and file it
```

- The reader's likely language is first; the document's own language is never offered.
- A correction is keyed by the ORIGINAL passage, so it survives ai-service's 7 days and a fresh translation.
- Publish and run the migration again: `php artisan vendor:publish --tag=ai-client-document-languages`.
- When a product replaces a file under the same ref: `DocumentLanguages::forget()` and `TranslationNotes::forget()`.
- `AI_DOCUMENT_LANGUAGES_TARGETS="en,fr"` offers fewer languages. From a setting an admin can change (1.152.0): `Languages::offerWith(fn () => ['en', 'fr'])`.

### The routes behind the viewer, and document jobs in a chat (1.117.0)

A product writes only who may open the document:

```php
TranslatedViewRoutes::mount('documents/{document}/translation', [MyController::class, 'translation']);

public function translation(Request $request, string $document, TranslatedViewAnswers $answers)
{
    // your own permission check first, then:
    return $answers->to($request, new TranslatedViewReader($ref, $user->id, [$user->language], mayReword: $isStaff));
}
```

The assistant's document tools (`ChatTurnInput::$documentTools`) answer with a card that polls and downloads a job:

```php
if ($card = $result->fileResult()) {           // the message's meta; its kind is ChatTurnResult::FILE_RESULT_CARD
    app(DocumentJobs::class)->remember($user->id, $card, $conversation->id);
}
DocumentJobRoutes::mount('assistant/document-jobs');   // inside the signed-in group, behind your own switch
```

- Publish the table: `php artisan vendor:publish --tag=ai-client-document-jobs`.
- Only the person whose chat started a job polls it or gets its file; anyone else gets a 404.

### The same file sent twice (1.125.0)

No AI and no call to ai-service: a hash of each file, in your own database, under the same refs as its language.

```bash
php artisan vendor:publish --tag=ai-client-document-fingerprints && php artisan migrate
php artisan ai:documents-fingerprint --dry-run   # then without it, once: the files you already hold
```

```php
$prints = app(DocumentFingerprints::class);
$prints->rememberFile($ref, $upload->getRealPath());   // at upload; remember($ref, $bytes) when you hold the bytes
$prints->copy($ref, $newRef);                          // you copied a file yourself
$prints->forget($ref);                                 // deleted, or replaced under the same ref

$prints->same($shown, $mayOpen);   // ['doc-1' => ['doc-7']]: doc-7 is exactly the same file as doc-1
```

- ⚠ `$mayOpen` is your permission check: pass only documents THIS reader may open. Naming any other tells them it exists.
- It informs and never blocks: one file may answer two requests. ai-ui's `SameFileNote` draws it.
- The backfill reads files through your `DocumentLanguageSource`.

### Searching inside documents

"Which document has the employer's address?" Publish the table (`vendor:publish --tag=ai-client-document-search`), name a
queue that is served (`ai-client.document_search.queue`), and bind a `DocumentLanguageSource` (above).

```php
Route::post('cases/{case}/documents/search', [MyController::class, 'search']);   // ⚠ POST: typed words never go in an address

public function search(Request $request, string $case, DocumentSearchAnswers $answers) {
    return $answers->to($request, $files);   // ref => name: every file THIS person may open, and no other
}

app(DocumentTexts::class)->forget($ref);     // deleted, or replaced under the same ref
app(DocumentSearch::class)->find($files, 'employer address');   // the same search, for an assistant's tool
```

- ⚠ `$files` is your permission check. Results, "still being read" and "could not be read" all name files.
- A file's own words cost nothing. A scan is read by a model once, when somebody first searches it: never on a timer.
- Words are encrypted, and opened in memory one document at a time to be looked through. What was typed is not kept.
- Capitals, accents, plurals and the spacing of a number do not matter; words in quotes have to stand together.
- `reading` not empty: ask again. ai-ui's `DocumentSearch` does all of it, and opens the page with the words marked.

### Office files seen as pages (1.111.0)

Put `Shirahcan\AiClient\Laravel\Documents\ViewAsPdf` on the routes that serve files. A page then asks for the same
address with the header `X-View-As: pdf` (a plain link: `?view_as=pdf`), and a Word, Excel, PowerPoint, OpenDocument,
RTF or CSV file comes back as a PDF to open in a tab.

- Your controller's own permission rule runs first; this only lays out what it answered.
- No AI. Made when somebody looks, kept encrypted for six hours by the file's content (`keptFor()`).
- Anything else, or a file that cannot be laid out, comes back as it was (`X-View-As: original` on the answer).
- Extend it and override `offered()` to put it behind your own switch.
- `$client->documents()->asPdf($bytes, 'budget.xlsx')` does the same for code that holds the bytes.

### Facts read out of a document (1.113.0)

```php
$read = $client->documents()->readAndWait($bytes, 'passport.jpg', 'passport');   // from a queued job; or read() and readStatus()
$read->get('expiry_date');      // "2031-04-15", or null: it is NOT THERE, which never means "fine"
$read->needsALook();            // the ones a person should hold against the document first
$read->values['expiry_date'];   // value, page, words, sure (high|medium|low), check, or (03/04/2025 read the other way)
```

- A named set ("any_document", "passport", "permit", "pay_stub", "bank_statement", "language_test"; `fieldSets()` lists them) or your own
  fields: `[['key' => 'net_pay', 'kind' => 'number', 'means' => 'the net pay for this period']]`.
- Code checks the answer in ai-service: the quoted words must be on the page, and a passport's own check digits must be right.
- The same file and fields are read once in seven days. Only because a person gave the document to be read, never on a timer.
- Never put a value over something a person typed. `wasCutShort()`: only the first 12 pages were read.

### Any document's text (1.144.0)

```php
$words = $client->documents()->wordsAndWait($bytes, 'resume.doc', seconds: 60);   // or words() and wordsStatus()
if ($words->isReady()) { $text = $words->text(); }        // pages joined; unread() says how many nobody could read
elseif ($words->isTheFilesFault()) { /* damaged or locked: tell the person */ }
else { /* down, or still pending: ours, try again later */ }
```

For code that reasons over words: a resume, a letter, a transcript. PDF, Word (.doc too) and other Office files, and
pictures. The words in the file cost nothing; only a page that is a picture is read by a model.

### What changed between two versions (1.119.0)

Two files a person brings need one line, and ai-ui's `CompareTool`. No table, no job.

```php
Route::middleware(['auth:...', 'my-switch'])->group(fn () => CompareRoutes::mount());   // ai/compare
```

Two files YOU hold (two agreements of a case) need one route more, and ai-ui's `CompareView`:

```php
abort_unless($mayOpenBoth, 403);
return ComparisonsController::answer(fn () => $comparisons->start($user, ['bytes' => $a, 'name' => 'Agreement sent.docx'],
    ['bytes' => $b, 'name' => 'Agreement signed.pdf'], about: ['case' => $case->id]), 202);

Comparisons::allowWhile(fn ($user, array $about) => ...);   // in a provider: asked again at every look
```

- PDF, Word, a scan or a photo, in any mix. Code finds the changes; a model only says what each one means.
- The `id` is sealed to the person who asked, whichever way it was started.
- "Nothing changed" (`comparison.same`) is only true when every page of both was read; `unread` names the pages that were not.
- Only because a person asked, never on a timer. Deleted after seven days.
- In a job or a tool: `$client->documents()->compare(...)`, `comparisonStatus($id)->changes()`.

### What was read, shown to a person who can set it right (1.118.0)

```php
// php artisan vendor:publish --tag=ai-client-document-facts && php artisan migrate
app(DocumentFacts::class)->remember($ref, $read);            // after a read, in the job that made it
app(DocumentFacts::class)->toCheck($refs, ['expiry_date']);  // by ref: how many wait for a look, for a badge on a list
app(DocumentFacts::class)->forget($ref);                     // replaced under the same ref, or deleted
DocumentFactRoutes::mount('documents/{document}/facts', [MyController::class, 'facts']);   // for ai-ui's DocumentFacts
```

- Your action decides who may open the document and hands `DocumentFactAnswers` a `DocumentFactReader`: may they set it right,
  which facts they see, and `decided`, called in the same transaction to write your own column.
- A person's answer is never replaced by a later read. Values and words are encrypted; `forget()` when the document is deleted.

### Notes on a page (1.121.0)

"Sign HERE": a note on a point or a box of a page, answered and marked done. The file is never changed. Publish the two
tables with `vendor:publish --tag=ai-client-document-notes`.

```php
DocumentNoteRoutes::mount('documents/{document}/notes', [MyController::class, 'notes']);   // for ai-ui's DocumentNotes
app(DocumentNotes::class)->open($refs, team: true);   // by ref: how many are open, for a badge on a list
app(DocumentNotes::class)->tally($refs, team: false);  // the finished ones counted too (1.123.0)
app(DocumentNotes::class)->send($ref, $person);       // every open private note: a file sent back takes its notes along
app(DocumentNotes::class)->forget($ref);              // the document was deleted
```

"Download with the notes" (1.126.0): give `DocumentNoteReader` a `file:` closure that returns `[bytes, name]`, and the panel
offers it (ai-ui 1.209.0). The copy has numbered marks on its pages and the notes at the end, as this person sees them; a
private one says "Only your team". It is made by ai-service (`AiDocuments::withNotes()`), kept nowhere, and the document
itself is not changed. An Office file is laid out as a PDF first.

A drafted note (1.128.0): with `drafts: true` and `about: 'Lease'` beside `file:`, the team can ask for a note about the place
they pointed at (`AiDocuments::noteDraft()`, queued, ai-ui 1.216.0). It is only proposed: they read it, change it and save it.
Asking after it answers 202 with `pending: true` until it is written (1.136.0), as every queued answer does.
In a walk: `# ai-canned: shared.document.note_draft=...` with `{"note": "..."}`.

- Your action decides who may open the document and hands `DocumentNoteAnswers` a `DocumentNoteReader`: are they the team, may
  they write, names for account ids, who a note is sent to, and `happened('sent'|'answered', $noteId)` to tell the other side.
- A note is the team's until it is sent; what the team said under it before then stays theirs. Sent words do not change.
- `$ref` names ONE file: another file sent in its place starts clean and the old notes stay with the old one.

### A document given to a human translator (1.127.0)

`Laravel\TranslationPacks`: one document goes to one translator by a private link and a code sent to their address, with
our own translation as a DRAFT in Word. Their file, a declaration they sign on screen and, where the rule asks, their
affidavit come back as one PDF for the sender to accept or send back. Our translation is never the certified one. Publish
the table with `vendor:publish --tag=ai-client-translation-packs`, schedule `ai:translation-packs-purge` daily, and bind:

```php
$this->app->bind(TranslationPackHost::class, MyHost::class);  // the rule your admins keep, your emails, the page's address
TranslationPackRoutes::mount('cases/{case}/documents/{ref}/translation', [MyController::class, 'translation']);  // ai-ui GetTranslated
Route::middleware('throttle:60,1')->group(fn () => TranslationPackRoutes::mountDoor('translate-for/{token}'));     // ai-ui TranslatorPage
app(TranslationPacks::class)->latest($subjectRef);            // by document: for a badge on a list
app(TranslationPacks::class)->forget($subjectRef, $ref);      // the document was deleted
```

⚠ The rule is DATA (`TranslationRule::problems()` says what is missing): who may not translate, what a certified
translator is, when an affidavit is needed, where it was read and when. With none set, nothing can be sent.

`$ai->documents()->statement([...])`, `->asWord($pdf)` and `->whole($files)` are the pieces it stands on; no AI in them.

### Page tools: join, split, reorder, turn, make smaller, clean a photo (1.116.0)

A product adds one line inside its signed-in group, behind its own switch, and draws `PageTools` from
`@shirahcan/ai-ui/documents`. There is no table and no job: the work is queued in ai-service, kept there seven days, and
opens only for the person who asked.

```php
Route::middleware(['auth:...', 'my-switch'])->group(fn () => PageToolRoutes::mount());   // ai/page-tools/{pages,photo}
```

- To put a result somewhere, take the run's id from the page: `PageToolRuns::isFor($id, $user)`, then `documents()->pagesFile($id, $output)`.
- From your own code: `documents()->pages($files, $outputs, $maxBytes)` and `tidyPhoto()`. No AI for pages; a photo asks a
  model only when it is not plain where the paper is.
- One file under a size limit (1.135.0): `documents()->smallerAndWait($bytes, $name, $maxBytes)` from a queued job, then
  `smallerFile($run->id)`. A photo stays a photo. Look at `metadata['fits']` before using it.
- A package of whole papers (1.135.0): `documents()->whole([['name' => ..., 'bytes' => ..., 'title' => 'Passport'], ...])`, up to
  60. Give titles: they are the bookmarks, and a file lost on the way is then refused.

### A scan of several papers, sorted into its documents (1.124.0)

"Sort into documents" on the same screen. A mount of its own, because it asks a model:

```php
Route::middleware(['auth:...', 'my-switch'])->group(fn () => ScanSortingRoutes::mount());   // ai/sort-scan
```

You wait for certain papers? Add a route of your own, and each document may come back matched to one of them:

```php
return ScanSorting::answer(fn () => $sorting->start($user, $pdf, $name, expected: $labels, people: $names, about: $asks), 202);
```

`about` (1.130.0) is what each paper asks for, in the order of `expected`, null where there is nothing to say. Give it when a
name does not name the paper itself: a payslip is matched to "Proof of funds" only when that is known to take pay stubs.

- It only proposes. The person sees every page, changes what is wrong, and `PageToolRoutes` makes the PDFs. The scan is not changed.
- Every page is in exactly one document whatever the model answers: code puts them there.
- In a job: `documents()->sortScan(...)`, `sortScanStatus($id)->documents`. Only because a person asked, never on a timer.

### One letter for many people (1.132.0)

A checked fillable document, filled in for each of up to 200 people and sent to each: an offer letter for forty workers. ai-ui's
`src/documents/bulk` (1.220.0) is the screen. Publish `ai-client-bulk-letters` (it needs the `ai-client-fillable` tables), bind
`BulkLetterHost`, schedule `ai:bulk-letters-purge` daily, and mount it behind your own action:

```php
BulkLetterRoutes::mount('cases/{case}/letters-to-many', [MyController::class, 'letters']);
return app(BulkLetterAnswers::class)->to($request, $subjectRef, $askedByRef);   // in that action, once you checked who may
```

- People come from what you offer (`BulkLetterHost::people`) or a spreadsheet (.xlsx, .csv). A model only says which column is
  which blank, is never told a cell, and the person confirms it: `documents()->table()`. Filling is code.
- Nothing goes out with a hole: whoever lacks something is left out by name. `3/4/2027` is never guessed at: the person says which
  number is the month. Each person is sent theirs once, `AI_BULK_LETTERS_A_MINUTE` at a time; one failure stops nobody else.
- Each copy is an ordinary `FillableRequest`. When the sender signs too, their own saved signature may go on every copy, and the
  words they agreed to are in each record. `mark()` must only ever give the asker THEIR OWN signature.
- Whoever was left out, or stopped, can be sent theirs later (1.150.0): `POST /{letter}/rest` answers with a new draft of the same letter with
  only them in it. They are carried over once. A sent letter says `later` (that draft or letter) and `may_send_rest`.
- A document nobody signs: `FillableRequests::send($request, $from, asLetter: true)`. It ends through `FillableNotices::ended()` with no record
  page; `$request->isLetter()` tells you, so your email does not say that it was signed.

### Loose pages put in reading order (1.129.0)

Ten photos of one lease, taken in any order. ai-ui's `PageTools` (1.217.0) shows "Put these in order" once you give it this address. A mount of its own, because it asks a model:

```php
Route::middleware(['auth:...', 'my-switch'])->group(fn () => PageOrderingRoutes::mount());   // ai/order-pages
```

- Pages that all say "3 of 7" are ordered by code. Anything less plain is read by a model: first and last words, dates, kind of page.
- It only proposes. Every page comes back exactly once whatever the model answers, one it could not see stays beside the page before it, and one Undo puts everything back.
- In a job: `documents()->orderPages($files, $pages)`, `orderPagesStatus($id)->pages`, 2 to 60 pages. Only because a person asked, never on a timer.

### Can this upload be read? (1.116.0)

```php
// php artisan vendor:publish --tag=ai-client-document-quality && php artisan migrate; bind DocumentLanguageSource (above)
app(DocumentQualities::class)->ask($ref);             // when a person has just sent it, never on a timer (1.120.0)
app(DocumentQualities::class)->notes($refs);          // by ref: only what is worth saying, for ai-ui's DocumentQualityNote
app(DocumentQualities::class)->forget($ref);          // replaced under the same ref, or deleted
```

⚠ It advises. Never refuse a document on it. `AI_DOCUMENT_QUALITY_QUEUE` names a queue your workers serve: somebody is waiting.

**Every upload, with nothing to write for each screen (1.134.0).** Put `CheckUploads` on the routes that take documents (wrap
it in a middleware of your own that holds your switch), call `UploadCheckRoutes::mount()`, and use ai-ui's
`receiveUploadChecks` and `UploadCheckNotes` (1.222). It covers a file with no row of its own, and one sent before the person
has an account.

- A file over 15 MB, ai-service's own limit, is not looked at and has no pass (1.137.0; it was sent, refused and reported).
- **The note stays with the document (1.138.0).** Publish the tag again and migrate (one added column), then call
  `app(DocumentQualities::class)->stored($storedId, $bytes)` in the one place your files are stored through, for every
  file, and `removed($storedId)` where they are deleted. `notesOnStored($ids)` then says it to everybody who can open the
  document, on any device; draw it with ai-ui's `UploadCheckNote` (`quality`, `reviewer`). It is found by the file itself, so
  copies have it too, and so does a file stored only later (up to a month). Give `notesOnStored` only ids that reader may open.
- A copy waits on this machine until the check has taken it, then it is deleted. The worker must be on the same machine.
- The upload's answer carries `X-Upload-Checks`: a sealed pass for each file. Forward or expose that header if you proxy.
- A route that calls `DocumentQualities::ask()` for its own document is checked once, and the pass is for that answer.

### What a government form asks and holds (1.139.0)

`documents()->readForm($pdf, ['form1.Page1.Name.FamilyName'])` reads an Adobe (XFA) form, dynamic ones too, or a plain PDF
form: `questions` (label, kind, choices, whether it is required), `sections`, every `field`, and the `values` you named.
No AI and nothing stored. A question's `label` is what is printed beside its box and is often empty; `spoken` is what a
screen reader says for it. The first of two with one name has no number, the second is `Name[1]`.
`validated` (1.143.0) says whether Validate was pressed in Adobe and passed, for a form with a barcode. ⚠ `null` means this
file cannot say (a scan, a printed copy, another form): ask the person, never read it as "no".

### Answers written into a government form (1.140.0)

`$made = documents()->fillForm($pdf, ['form1.Page1.Name.FamilyName' => 'Doe'])` gives the filled `pdf`, for Adobe's dynamic
forms and plain ones. Everything else in the file stays the government's own, the Validate button included. No AI, nothing
stored. ⚠ The form comes back even when an answer did not go in, so read `nowhere` (no such box), `notAChoice` (none of
that list's answers) and `tooLong` (written, but its end cannot be read on the page) and say so. A tick takes `1`, `yes`
or `true`; a list takes its choice's `value`, not its words.
`finishForm($pdf, $values, ['F[0].Signature[0]' => $png])` (1.141.0) gives the same form signed and final. It refuses a form
with a barcode, and a signature whose box is not there. A form only Adobe draws ("Please wait..." anywhere else) comes back as
ordinary pages that open on any phone (1.148.0), and `pages` says which page each box came to stand on; `places`
(1.149.0) says where, as `fillPlaces()` takes it, for a second person who signs the copy that the first one signed. With no values and no
signatures it is a plain copy to read, attach or print.

### A government form checked by its own rules (1.142.0)

`documents()->checkForm($pdf)` runs the scripts behind the form's own Validate button, without Adobe, and gives `complete`
and every one of its `problems` at once (`field_id`, `kind`: missing or wrong, `question` and `said` in the form's own
words). ⚠ It is a check only: it makes no barcode and marks nothing, so tell people they still press Validate in Adobe.
`null` means the form carries no rules, never "nothing is wrong". `validated` says the copy was already validated in Adobe.

### A seal inside a finished PDF (1.116.0)

`documents()->seal($pdf, 'reason')` gives the sealed file, or NULL when ai-service has no certificate: keep the file and
never call it sealed. ⚠ Seal LAST: anything done to the file afterwards breaks the seal, which is its purpose.
While a document is with people (1.147.0): `readdress($participant, $email, $from)` sends it to another address for somebody
written down wrong, takes out what the wrong reader typed, and nobody else signs again: close the old link in the same
transaction. `moreTime($request, $until, $from)` gives another last day, also after the last one has passed; whoever had
signed stays signed, and the rest are invited again.
Signed by hand (1.151.0): `onPaper($participant, $ref, $sha256, $identity, $from)` takes a printed copy that a PERSON has looked at,
for the last one to sign (`othersLeft()` names who is before them). That PDF is then the finished document, with the record page
added, and the record says it was signed on paper. `PaperCopy::toPrint()` gives them the pages to print, with what the others wrote.

A document everybody has filled in and signed is sealed for you (1.122.0) once you bind a `Fillable\DigitalSeal` whose
`wanted()` says yes; `DigitalSeal::on($request)` then says `sealed`, `no_certificate` or `failed`. It never holds the
document back. For a PDF you finish yourself: `[$filled, $became] = app(DigitalSeal::class)->onto($filled, 'reason')`.
`checkSeal($pdf)` says `sealed`, `unchanged` and `ours` for a copy somebody brings.

### Any upload made fillable (1.108.0)

```php
$doc = $client->documents()->fillable($bytes, 'agreement.docx',
    roles: [['key' => 'client', 'name' => 'Client']],
    facts: ['client_name' => "the client's full legal name"]);   // keys and meanings, NEVER values
$doc = $client->documents()->fillableStatus($doc->run->id);      // from a queued job, until ready or failed
$doc->blanks;      // id, page, rect, type, label, role, required, group, fact, place
$doc->toPlace();   // positions only the AI saw: a person places these
$pdf = $client->documents()->fillableFile($doc->run->id)['bytes'];   // keep this: every rect refers to it
```

Its pages as pictures, for ai-ui's `/fillable` screens (no AI; ten at a time; keep them, do not draw them again):

```php
$jpegs = $client->documents()->pagePictures($pdf, first: 0);   // [0 => bytes, 1 => bytes, ...]; empty past the end
```

Then set the answers and signatures onto it (no AI, nothing stored by ai-service):

```php
$filled = $client->documents()->fillPlaces($pdf, [
    [...$blank, 'value' => 'Ana Lima'],              // text, date, number, choice; true / false for a tick box
    [...$sign, 'value' => ['image' => $base64Png]],  // or ['typed' => 'Ana Lima']
], record: ['title' => 'Signing record', 'sections' => [['heading' => 'Ana Lima', 'rows' => [['Signed', $when]]]]]);
$filled->pdf; $filled->sha256; $filled->tight;       // keep the sha256: FilledDocument::isUnchanged($copy, $sha256)
```

Or hand the document over as a form anybody can fill in, in a browser or any PDF reader (1.111.0, no AI):

```php
$form = $client->documents()->formPdf($pdf, [
    [...$blank, 'value' => 'Ana Lima'],                  // there already when it opens, and can be changed
    [...$fee, 'value' => 'CAD 1,200', 'fixed' => true],  // printed on the page, cannot be changed
    $sign,                                               // a line to type a name on, or to print and sign
]);
$form->pdf; $form->fields; $form->leftOut;               // leftOut: places for a file, which a form cannot hold
```

A second AI look while somebody edits the layout (1.109.0), for what was missed or what they ask for in words:

```php
$look = $client->documents()->reviseFillable($pdf, $roles, $blanks, request: 'The tenant fills in section 3', facts: $facts);
$look = $client->documents()->revisionStatus($look->run->id);   // until ready or failed
$look->changes;   // [{do: add|change|remove, ..., why}]: a person accepts or refuses each; never apply them yourself
$look->roles;     // new people those changes need
$look->notes;     // what could not be done; show them. `looked` is `partly` when some pages could not be read
```

- While reading an upload, `$doc->run->metadata` carries `parts` and `parts_done` for a progress line.
- A blank's `same_as` (1.110.0) is the id of the blank it repeats: asked once, printed in every place. Send repeats to
  `fillPlaces()` with the first one's value; `AnswerSheet::items()` already does.
- ⚠ A person checks the blanks before the document is used. `named` is `measured` when no model answered.
- PDF, Word, JPEG, PNG, WebP; at most 60 pages and 15 MB. ai-service deletes its copy, so store the PDF and blanks.

### Logos and pictures on a document (1.153.1)

An employer's offer letter must not reach a candidate without the employer's logo. ai-service finds the pictures a file
carries, takes one out of a scan, tidies an upload, and sets pictures onto the pages. No AI, and it stores nothing.

```php
$docs = $client->documents();
$docs->findPictures($pdf);                                // ->pages (sizes), ->pictures: bytes, page, pages, rect, how, width, clear
$docs->takePicture($pdf, page: 0, rect: [40, 30, 190, 80]);   // what stands inside a box somebody drew, its paper taken away
$docs->tidyPicture($uploaded, clear: true);               // PNG, JPEG, WebP, HEIC or SVG, made ready to place
$done = $docs->placePictures($pdf, [['id' => 'logo', 'bytes' => $png, 'page' => 0, 'rect' => $rect, 'on' => 'every']], removed: []);
```

For a document people fill in or sign, keep each picture in your storage and hand them over with the layout:

```php
$picture = ['id' => 'logo', 'ref' => $files->put($p->bytes, $p->filename('logo')), 'sha256' => $p->sha256, 'name' => 'Our logo',
    'page' => 0, 'rect' => $rect, 'on' => 'every',        // this | first | every | rest (all but the first)
    'behind' => false, 'opacity' => 1, 'width' => $p->width, 'height' => $p->height];
$version = $templates->check($template, $base, $pages, $roles, $blanks, 'employer:7', pictures: [$picture], removed: []);
$version->file_ref;                    // WITH the logo: what is previewed, sent, signed and sealed
$version->base();                      // {ref, sha256} WITHOUT it: give THIS one to the next check()
app(Pictures::class)->earlier('employer:7');   // what they used before, to offer again
app(Pictures::class)->onto($base, [$picture])->pdf;   // a preview
```

- Publish `ai-client-fillable` again and migrate: four nullable columns on `fillable_versions`. Your clean-up of stored files must
  know `base_ref` and every `pictures[].ref`.
- ⚠ Offer the logo the owner already saved with you first; most people should never have to upload one.
- ⚠ A person says which picture is the logo: a signature may be among the found ones. Say when it would print soft: `width`
  over the inches it takes up, under about 150.
- A picture that differs on each copy (a passport photo) is a blank of type `photo`, with `fit` of `whole` or `fill`. Its answer is
  `{ref, name, sha256, crop?}`. Ask for such places with `fillable(..., photos: true)` and `reviseFillable(..., photos: true)`; without
  that they come back as `file`. When you call `AnswerSheet::items()` yourself, give it your `FillableFiles`.
- `translate(..., keepLook: true, keepPictures: true)` puts a scan's own logos and photos back on the page drawn again. Signatures and
  stamps never come back.

### Templates, sending and signing (1.108.0): `Laravel\Fillable`

`php artisan vendor:publish --tag=ai-client-fillable`, migrate, bind `FillableFiles` (your storage) and `FillableNotices`
(your emails), and optionally your own `SigningRecord` (its words). `AI_FILLABLE_QUEUE` names the queue that seals.

```php
$template = $templates->create('Retainer', ownerRef: 'consultant:12');
$version = $templates->check($template, $pdf, $pages, $roles, $blanks, checkedByRef: 'consultant:12');  // LayoutProblem names every fault
$request = $requests->draft($version, 'consultant:12', 'Retainer for Ana', [['name' => 'Ana', 'role' => 'client'], ...], ['ordering' => 'in_order']);
$requests->prefill($request, ['fee' => '4500.00']);       // the sender's part; FACT and SUGGESTED too, never a signature
$requests->send($request);                                // invite() is called for whoever's turn it is
$requests->answer($participant, $values); $requests->finish($participant, $wordsTheyAgreedTo, $identity, ['ip' => $ip]);
```

- ⚠ WHO may open a participant's page is YOUR door: links, codes and accounts stay in the product.
- A refusal is `CannotDoThat`, in words for the person, with `$missing` by blank. Call `expireDue()` from your scheduler.
- The last finish seals: a changed answer, event or stored file stops it. `SealFillableRequestJob` is safe to run again.

## Failures are typed, because the remedies differ

| Exception | Means | What to do |
|---|---|---|
| `AllProvidersFailedException` | every credential refused | degrade to the deterministic path; carries the attempt trail |
| `AiOverBudgetException` | hard spend cap reached | raise the cap or find the loop - takes effect next request |
| `NoCompliantCredentialException` | sensitive task, no cleared key | a human clears one; **never** retry |
| `AiUnavailableException` | service unreachable | treat exactly as "all providers failed" today |
| `AiRequestRefusedException` | the service answered and REFUSED the request | read `->getMessage()`: it says what to fix. `->status`, `->errorCode` |

⚠ `AiRequestRefusedException` **subclasses `AiUnavailableException` on purpose**, so every
existing degrade path still catches it unchanged. Before 1.3 a refused write arrived as
"ai-service returned an error (HTTP 422)", which sent a reader to check whether the service
was up - it was - instead of at the sentence saying what to fix. Catch it FIRST if you show
operators what the service said.

⚠ `over_budget` is **not** an outage and must never be folded into it. Opposite remedies,
and a caller that conflates them sends an operator to the wrong place.

⚠ `NoCompliantCredentialException` is what protects a client's passport. Retrying or
falling back here would send identity documents or supplier invoices to a training tier.

## Testing

`FakeAiClient` is part of the contract, not a convenience - three products depend on one
service, and if testing an AI path needed that service running, each suite would go flaky
for reasons unrelated to the code under test.

```php
$fake = (new FakeAiClient())
    ->queue(['action' => 'ask'])
    ->queueSearch([['url' => 'https://www.canada.ca/x', 'title' => 'x']])
    ->queuePage('https://www.canada.ca/x', ['url' => '...', 'title' => 'x', 'text' => '...', 'bytes' => 9])
    ->queueUsageReport(['totals' => ['calls' => 42], 'by_outcome' => ['ok' => 40, 'failed' => 2]])
    ->queueModelStatus([['provider' => 'gemini', 'model' => 'gemini-2.5-flash']]);

$this->app->instance(AiClient::class, $fake);
```

⚠ **A fake must cover the WHOLE surface, and this one did not.** Until 1.0,
`usageReport()`, `myUsageReport()` and `modelStatus()` were not overridden, so they
inherited the real client and made **live HTTP calls from inside a test**. Portify's
`ConsoleUsageTest` asserted its admin console reported 3 AI calls and was handed **2,398**
by a reachable ai-service; it had been testing the network, not the controller, ever since
that console moved off the local ledger. A fake that silently falls through to the real
transport is worse than no fake, because it makes a networked test look isolated.

⚠ **`FakeAiAdmin` models the RULES, not just the shape.** It rotates on a repeated
(provider, label), refuses to grant clearance through a plain update, fingerprints
instead of returning a key, lists products with no cap, and keeps a global stop distinct
from a product stop. `(new FakeAiClient())->withoutAdminKey()` is how a console's "you
are not authorised" branch gets exercised - the deployment mistake most easily made is
shipping the console to a product whose env never got the key.

⚠ **An exhausted queue THROWS** rather than returning something empty, and an unregistered
URL fetches to `null`. A fake that invents a plausible answer lets a test pass while
asserting nothing.

## Migrating from `shirahcan/ai-waterfall`

The old names (`Shirahcan\AiWaterfall\*`, `AiWaterfallClient`, `FakeAiWaterfall`,
`config('ai-waterfall.*')`) are GONE as of 1.17.0. The `compat.php` aliases were removed once
a sweep of every consuming product found zero uses. If a
product still has one, rename it: `Shirahcan\AiWaterfall\` -> `Shirahcan\AiClient\`,
`AiWaterfallClient` -> `AiClient`, `FakeAiWaterfall` -> `FakeAiClient`,
`config('ai-waterfall.*')` -> `config('ai-client.*')`. The env var names are unchanged.

⚠ **Removed in a minor, deliberately.** Removing public names is breaking by the book, but a
major would have reached nobody (`^1` excludes `2.0`) while the zero-use sweep shows nothing
breaks. The caret delivering it is the point (see below).

⚠ **1.0 is for the caret, not for tidiness.** On a 0.x package `^0.4` **excludes** `0.5.0`,
so a release reached nobody until four `composer.json` files were hand-edited. That is
exactly how Portify ended up on v0.4.5, MployNow on v0.4.2 and finance-suite on v0.3.0 at
the same time, on one box, with MployNow unable to stream or embed and nothing saying so.
