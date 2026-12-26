<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\FilledDocument;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Throwable;

/**
 * The seal inside a finished document (1.122.0): any PDF reader then says whether that copy was changed since. No AI.
 *
 * Off until a product binds its own subclass whose wanted() says yes. ⚠ It is the LAST thing done to the file. ⚠ It never
 * holds a signed document back: with no certificate, or a service that is down, the document is finished as it is, and
 * what happened is returned so the product can SAY that this copy is not sealed.
 */
class DigitalSeal
{
    public const SEALED = 'sealed';

    /** ai-service has nothing to seal with on this machine. */
    public const NO_CERTIFICATE = 'no_certificate';

    public const FAILED = 'failed';

    public function __construct(private readonly AiClient $client) {}

    protected function wanted(): bool
    {
        return false;
    }

    /**
     * For the signing record, which is printed BEFORE the seal goes on: how anybody can check their copy, and never that
     * this one is sealed. Empty when not wanted.
     */
    public function howToCheck(): string
    {
        return $this->wanted() ? 'If this copy carries a digital seal, a PDF reader such as Adobe Acrobat Reader shows it, and says whether the file was changed after it was sealed.' : '';
    }

    /** What became of the seal on this finished document, from its own record of events; null when there never was one. */
    public static function on(FillableRequest $request): ?string
    {
        return ((array) json_decode((string) $request->events->where('kind', 'completed')->last()?->details, true))['seal'] ?? null;
    }

    /** @return array{0: FilledDocument, 1: ?string} the file to keep, and what became of the seal; null when not wanted */
    public function onto(FilledDocument $filled, string $reason): array
    {
        if (! $this->wanted()) {
            return [$filled, null];
        }
        try {
            $sealed = $this->client->documents()->seal($filled->pdf, mb_substr($reason, 0, 200));

            return $sealed === null ? [$filled, self::NO_CERTIFICATE] : [$sealed, self::SEALED];
        } catch (Throwable $e) {
            report($e);

            return [$filled, self::FAILED];
        }
    }
}
