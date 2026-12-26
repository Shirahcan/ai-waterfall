<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Who may open a pack with no account (1.127.0): the link AND a code sent to the translator's own address, in the browser
 * that entered it. A link alone says only who it is for. Hashes are kept; the link itself is kept encrypted, so a reminder
 * sends the same one.
 */
final class PackDoor
{
    public const CODE_MINUTES = 15;

    public const TRIES = 5;

    public const AGAIN_SECONDS = 60;

    /** Long enough to read, translate a page and sign without being asked twice in one sitting. */
    public const VISIT_HOURS = 8;

    public const VISIT_HEADER = 'X-Translation-Visit';

    public function __construct(private readonly TranslationPackHost $host) {}

    /** @return array{token: string, token_hash: string} */
    public static function newKey(): array
    {
        $token = Str::random(48);

        return ['token' => $token, 'token_hash' => hash('sha256', $token)];
    }

    public function find(string $token): TranslationPack
    {
        $pack = TranslationPack::query()->where('token_hash', hash('sha256', $token))->first();
        if ($pack === null) {
            throw new HttpException(404, 'This link is not valid. Check you used the most recent email.');
        }
        if ($pack->status === TranslationPack::CANCELLED) {
            throw new HttpException(410, 'This translation is no longer needed.');
        }
        if ($pack->expires_at->isPast() || $pack->purged_at !== null) {
            throw new HttpException(410, 'This link no longer works. Ask the person who sent it for a new one.');
        }

        return $pack;
    }

    public function sendCode(string $token): void
    {
        $pack = $this->find($token);
        if ($pack->code_sent_at?->gt(now()->subSeconds(self::AGAIN_SECONDS))) {
            throw new HttpException(429, 'A code was sent a moment ago. Check your inbox, or try again in a minute.');
        }
        $code = (string) random_int(100000, 999999);
        $pack->update(['code_hash' => Hash::make($code), 'code_sent_at' => now()]);
        $this->host->tell('code', $pack, ['code' => $code, 'minutes' => (string) self::CODE_MINUTES]);
    }

    /** @return string the visit key for this browser, given once */
    public function enter(string $token, string $code): string
    {
        $pack = $this->find($token);
        if ($pack->code_attempts >= self::TRIES) {
            throw new HttpException(423, 'Too many wrong codes. Ask the person who sent this to send you a new link.');
        }
        if ($pack->code_hash === null || $pack->code_sent_at === null || $pack->code_sent_at->lt(now()->subMinutes(self::CODE_MINUTES))) {
            throw new HttpException(422, 'That code has expired. Send yourself a new one.');
        }
        if (! Hash::check(trim($code), $pack->code_hash)) {
            $pack->increment('code_attempts');
            throw new HttpException(422, 'That code is not right. Check the most recent email.');
        }
        $visit = Str::random(40);
        $pack->update(['visit_hash' => hash('sha256', $visit), 'verified_at' => now(), 'code_hash' => null, 'code_attempts' => 0]);

        return $visit;
    }

    public function isOpenTo(TranslationPack $pack, ?string $visit): bool
    {
        return $visit !== null && $visit !== '' && $pack->visit_hash !== null && $pack->verified_at !== null
            && $pack->verified_at->gt(now()->subHours(self::VISIT_HOURS)) && hash_equals($pack->visit_hash, hash('sha256', $visit));
    }
}
