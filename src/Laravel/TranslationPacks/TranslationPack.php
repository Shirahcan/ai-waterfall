<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One document given to one human translator, and what they gave back (1.127.0). Changed only by {@see TranslationPacks}.
 * `subject_ref`, `document_ref` and `asked_by` are the PRODUCT'S own keys.
 */
class TranslationPack extends Model
{
    use HasUuids;

    /** Our draft is being made for the translator to work from. */
    public const PREPARING = 'preparing';

    /** With the translator. */
    public const WAITING = 'waiting';

    /** They finished; their files are being put together. */
    public const JOINING = 'joining';

    /** Everything is back, for the person who asked to look at. */
    public const RETURNED = 'returned';

    public const ACCEPTED = 'accepted';

    public const CANCELLED = 'cancelled';

    /** The translator said no, or said they are somebody the rule does not allow. */
    public const DECLINED = 'declined';

    public const OPEN = [self::PREPARING, self::WAITING, self::JOINING, self::RETURNED];

    protected $table = 'ai_translation_packs';

    protected $guarded = [];

    protected $hidden = ['token_hash', 'token', 'code_hash', 'visit_hash', 'answers'];

    protected $attributes = ['code_attempts' => 0];

    protected $casts = [
        'rule' => 'array', 'files' => 'encrypted:array', 'statement' => 'array', 'answers' => 'encrypted:array', 'events' => 'encrypted:array',
        'translator_name' => 'encrypted', 'translator_email' => 'encrypted', 'message' => 'encrypted', 'title' => 'encrypted',
        'token' => 'encrypted', 'code_attempts' => 'integer', 'code_sent_at' => 'datetime', 'verified_at' => 'datetime',
        'expires_at' => 'datetime', 'signed_at' => 'datetime', 'ended_at' => 'datetime', 'purged_at' => 'datetime',
    ];

    public function theRule(): TranslationRule
    {
        return TranslationRule::fromArray($this->rule);
    }

    /** @return ?array{ref: string, name: string, mime: string} */
    public function file(string $which): ?array
    {
        return $this->files[$which] ?? null;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
