<?php

namespace Shirahcan\AiClient\Laravel\Fillable\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A document somebody prepared. What it looks like lives in its versions. */
class FillableTemplate extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = ['reusable' => 'boolean', 'current_version' => 'integer', 'archived_at' => 'datetime'];

    public function versions(): HasMany
    {
        return $this->hasMany(FillableVersion::class, 'template_id');
    }

    /** The checked layout to send, or null while nobody has checked one. */
    public function current(): ?FillableVersion
    {
        return $this->versions()->where('number', $this->current_version)->first();
    }
}
