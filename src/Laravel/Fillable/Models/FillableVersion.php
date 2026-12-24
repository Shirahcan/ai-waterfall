<?php

namespace Shirahcan\AiClient\Laravel\Fillable\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One checked layout, frozen: what somebody signed must never change afterwards. A correction is the next number. */
class FillableVersion extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['number' => 'integer', 'pages' => 'array', 'roles' => 'array', 'blanks' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A checked document version never changes; make a new version.'));
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(FillableTemplate::class, 'template_id');
    }

    /** @return array<string, array<string, mixed>> */
    public function blanksById(): array
    {
        return array_column($this->blanks, null, 'id');
    }
}
