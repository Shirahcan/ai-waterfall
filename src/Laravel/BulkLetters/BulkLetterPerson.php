<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;

/** One person a letter is made for, and what became of theirs (1.132.0). */
class BulkLetterPerson extends Model
{
    use HasUuids;

    /** The letter is still being set up. */
    public const NEW = 'new';

    public const WAITING = 'waiting';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** Not sent on purpose: taken off the list, or something was still missing (`problem` says what). */
    public const LEFT_OUT = 'left_out';

    /** Keys of `typed` that are not blanks. */
    public const NAME = '@name';

    public const EMAIL = '@email';

    protected $table = 'ai_bulk_letter_people';

    protected $guarded = [];

    protected $hidden = ['cells', 'typed', 'ready', 'email_key'];

    protected $casts = ['position' => 'integer', 'included' => 'boolean', 'cells' => 'encrypted:array', 'typed' => 'encrypted:array',
        'ready' => 'encrypted:array', 'sent_at' => 'datetime'];

    public function letter(): BelongsTo
    {
        return $this->belongsTo(BulkLetter::class, 'letter_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(FillableRequest::class, 'request_id');
    }

    /** Finds a second letter to one address without keeping the address readable. */
    public static function keyOf(string $email): string
    {
        return hash_hmac('sha256', strtolower(trim($email)), (string) config('app.key'));
    }
}
