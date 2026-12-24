<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use Shirahcan\AiClient\Laravel\Fillable\Models\FillableParticipant;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;

/**
 * How a product tells people, in its own emails and links. Bind an implementation.
 * Called after the change is saved. The tool holds no link or code: who may open what is the product's door.
 */
interface FillableNotices
{
    /** It is this person's turn. */
    public function invite(FillableParticipant $participant): void;

    /** Completed, declined, cancelled or expired: `$request->status`. On completed, `result_ref` is the sealed file. */
    public function ended(FillableRequest $request): void;
}
