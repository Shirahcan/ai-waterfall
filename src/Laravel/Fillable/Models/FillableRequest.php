<?php

namespace Shirahcan\AiClient\Laravel\Fillable\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One sending of one version, to the people who fill it in. */
class FillableRequest extends Model
{
    use HasUuids;

    public const DRAFT = 'draft';

    public const SENT = 'sent';

    /** Everybody is done and the sealed file is being made. */
    public const SEALING = 'sealing';

    public const COMPLETED = 'completed';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const TOGETHER = 'together';

    public const IN_ORDER = 'in_order';

    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime', 'expires_at' => 'datetime', 'ended_at' => 'datetime'];

    public function version(): BelongsTo
    {
        return $this->belongsTo(FillableVersion::class, 'version_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(FillableParticipant::class, 'request_id')->orderBy('position')->orderBy('created_at')->orderBy('id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(FillableAnswer::class, 'request_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(FillableEvent::class, 'request_id')->orderBy('number');
    }

    /**
     * Nobody was asked to do anything: it is given to people as it is, so nothing may say that anybody signed it
     * (1.132.0; {@see \Shirahcan\AiClient\Laravel\Fillable\FillableRequests::send()}).
     */
    public function isLetter(): bool
    {
        return $this->participants()->where('does', '!=', FillableParticipant::COPY)->doesntExist();
    }
}
