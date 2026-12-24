<?php

namespace Shirahcan\AiClient\Laravel\Fillable\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One thing that happened, written once ({@see \Shirahcan\AiClient\Laravel\Fillable\Trail}). */
class FillableEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['number' => 'integer'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An event is written once and never changed.'));
        static::deleting(fn () => throw new LogicException('An event is written once and never removed.'));
    }
}
