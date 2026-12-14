<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\Support\database\factories\SupportRequestFactory;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * A written message from a user who asks for help. An admin answers it.
 *
 * @property int $id
 * @property int $user_id the user who wrote it
 * @property Channel $channel the app that sent it: the user app or the driver app
 * @property ?int $trip_id the trip it is about, when the user named one
 * @property string $body the text of the user, as the user wrote it
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read User $user
 * @property-read ?Trip $trip
 * @property-read ?SupportRequestTriage $latestTriage
 */
class SupportRequest extends Model
{
    /** @use HasFactory<SupportRequestFactory> */
    use HasFactory;

    /** The most characters a support request may have. */
    public const int MaxBodyLength = 2000;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'channel',
        'trip_id',
        'body',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Trip, $this>
     */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /**
     * The current triage: the last one that the model wrote. Null when the support request has no triage yet.
     *
     * @return HasOne<SupportRequestTriage, $this>
     */
    public function latestTriage(): HasOne
    {
        return $this->hasOne(SupportRequestTriage::class)->latestOfMany();
    }

    protected static function newFactory(): SupportRequestFactory
    {
        return SupportRequestFactory::new();
    }
}
