<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;

/**
 * One checked document made for many people, each with their own facts (1.132.0). Changed only by {@see BulkLetters}.
 * `subject_ref` and `asked_by` are the PRODUCT'S own keys.
 */
class BulkLetter extends Model
{
    use HasUuids;

    /** Being set up; nothing has gone to anybody. */
    public const DRAFT = 'draft';

    public const SENDING = 'sending';

    /** Everybody's was tried. Whose failed says so on their own row. */
    public const SENT = 'sent';

    /** Stopped before everybody's had gone. */
    public const CANCELLED = 'cancelled';

    protected $table = 'ai_bulk_letters';

    protected $guarded = [];

    protected $hidden = ['setup'];

    protected $casts = ['setup' => 'encrypted:array', 'sent_at' => 'datetime', 'ended_at' => 'datetime', 'emptied_at' => 'datetime'];

    public function version(): BelongsTo
    {
        return $this->belongsTo(FillableVersion::class, 'version_id');
    }

    public function people(): HasMany
    {
        return $this->hasMany(BulkLetterPerson::class, 'letter_id')->orderBy('position');
    }

    public function set(string $key, mixed $default = null): mixed
    {
        return $this->setup[$key] ?? $default;
    }

    /** @return list<string> the parts of the document somebody has something to do in, as they stand in it */
    public function parts(): array
    {
        $asked = array_column($this->version->blanks, 'role', 'role');

        return array_values(array_filter(array_column($this->version->roles, 'key'), fn (string $key) => isset($asked[$key])));
    }

    /** The part one of these takes: `me`, `each`; null when nobody does. */
    public function partOf(string $who): ?string
    {
        foreach ($this->parts() as $key) {
            if (($this->set('roles', [])[$key]['is'] ?? null) === $who) {
                return $key;
            }
        }

        return null;
    }
}
