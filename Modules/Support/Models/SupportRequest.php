<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Modules\Support\Data\SupportRequestFilterData;
use Modules\Support\database\factories\SupportRequestFactory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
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
 * @property-read Collection<int, SupportRequestTriage> $triages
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
     * Each draft answer that an admin asked for, also a pending one and a failed one.
     *
     * @return HasMany<SupportRequestDraft, $this>
     */
    public function drafts(): HasMany
    {
        return $this->hasMany(SupportRequestDraft::class);
    }

    /**
     * Each triage that the model wrote for the support request.
     *
     * @return HasMany<SupportRequestTriage, $this>
     */
    public function triages(): HasMany
    {
        return $this->hasMany(SupportRequestTriage::class);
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

    /**
     * Only the support requests that wait for an answer of the model: the ones that have no triage, and the ones
     * whose current triage failed on the queue before a model answered (TriageFailureReason::withoutAnAnswer()).
     * A triage that failed because the answer was not valid is not here: a new run pays for the same result.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waitingForTriage(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->doesntHave('triages')
            ->orWhereHas('latestTriage', fn (Builder $triage) => $triage->whereIn('failure_reason', TriageFailureReason::withoutAnAnswer())));
    }

    /**
     * Only the support requests whose current triage has the category and the priority of the filter. A value
     * of the filter that is null does not filter. With a filter, a support request without a triage, or with a
     * failed triage, is not in the result: it has no category and no priority.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function triagedAs(Builder $query, SupportRequestFilterData $filter): void
    {
        if (! $filter->category && ! $filter->priority) {
            return;
        }

        $this->joinLatestTriage($query);

        $query
            ->when($filter->category, fn (Builder $query) => $query->where('latest_triage.category', $filter->category))
            ->when($filter->priority, fn (Builder $query) => $query->where('latest_triage.priority', $filter->priority));
    }

    /**
     * The sequence of the list of an admin. First are the support requests that a human must read because the
     * model gave no usable triage: the ones without a triage and the ones whose current triage failed. Their
     * rank is above the rank of each priority. Then the highest priority of the current triage, by the rank of
     * SupportRequestPriority. In one rank, the support request that Oktopus stored first is first, by its id.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function mostUrgentFirst(Builder $query): void
    {
        $this->joinLatestTriage($query);

        $priorities = SupportRequestPriority::cases();
        $ranks = array_map(fn (SupportRequestPriority $priority): int => $priority->rank(), $priorities);

        $query
            ->orderByRaw(
                'case when latest_triage.id is null or latest_triage.status = ? then ? '
                    .str_repeat('when latest_triage.priority = ? then ? ', count($priorities))
                    .'else 0 end desc',
                [
                    TriageStatus::Failed->value,
                    max($ranks) + 1,
                    ...array_merge(...array_map(
                        fn (SupportRequestPriority $priority): array => [$priority->value, $priority->rank()],
                        $priorities,
                    )),
                ],
            )
            ->orderBy('support_requests.id');
    }

    /**
     * Joins each support request to its current triage, with the name `latest_triage`: the row with the highest
     * id. A support request without a triage stays in the result, with null in each column of the triage.
     * The query has the join one time, also when two scopes ask for it.
     *
     * @param  Builder<self>  $query
     */
    private function joinLatestTriage(Builder $query): void
    {
        $table = 'support_request_triages as latest_triage';

        if (collect($query->getQuery()->joins)->contains(fn (JoinClause $join): bool => $join->table === $table)) {
            return;
        }

        $query
            ->select('support_requests.*')
            ->leftJoin($table, fn (JoinClause $join) => $join
                ->on('latest_triage.support_request_id', '=', 'support_requests.id')
                ->where('latest_triage.id', '=', fn (QueryBuilder $latest) => $latest
                    ->selectRaw('max(id)')
                    ->from('support_request_triages')
                    ->whereColumn('support_request_id', 'support_requests.id')));
    }

    protected static function newFactory(): SupportRequestFactory
    {
        return SupportRequestFactory::new();
    }
}
