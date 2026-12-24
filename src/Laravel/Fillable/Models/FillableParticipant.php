<?php

namespace Shirahcan\AiClient\Laravel\Fillable\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's part in a request. `identity` is how the product knew it was them, in the product's words. */
class FillableParticipant extends Model
{
    use HasUuids;

    /** Fills in and signs the blanks of their role. */
    public const COMPLETE = 'complete';

    /** Reads it and says yes or no; has no blanks. */
    public const APPROVE = 'approve';

    /** Is sent the finished document. */
    public const COPY = 'copy';

    public const WAITING = 'waiting';

    public const INVITED = 'invited';

    public const DONE = 'done';

    public const DECLINED = 'declined';

    protected $guarded = [];

    protected $casts = ['position' => 'integer', 'identity' => 'array', 'invited_at' => 'datetime', 'opened_at' => 'datetime', 'done_at' => 'datetime'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(FillableRequest::class, 'request_id');
    }
}
