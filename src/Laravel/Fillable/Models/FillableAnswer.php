<?php

namespace Shirahcan\AiClient\Laravel\Fillable\Models;

use Illuminate\Database\Eloquent\Model;

/** One blank's answer, encrypted. `source` says whose words they are. */
class FillableAnswer extends Model
{
    /** The person whose blank it is typed, ticked or signed it. */
    public const PERSON = 'person';

    /** The sender filled it in before sending. */
    public const SENDER = 'sender';

    /** The product already knew it. */
    public const FACT = 'fact';

    /** An assistant suggested it. It counts as answered only once a person confirms, which makes it PERSON. */
    public const SUGGESTED = 'suggested';

    protected $guarded = [];

    protected $casts = ['value' => 'encrypted:json'];
}
