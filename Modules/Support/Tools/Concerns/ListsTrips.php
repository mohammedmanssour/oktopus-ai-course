<?php

namespace Modules\Support\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Modules\Shared\Support\Money;
use Modules\Support\Tools\Arguments\DateRange;
use Modules\Support\Tools\Results\Page;
use Modules\Support\Tools\Results\TripList;
use Modules\Trips\Enums\TripStatus;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use Money\Currency;

/**
 * The arguments, the validation, the query, and the result of a tool that lists trips: ListTrips for the trips that
 * the user requested, and ListDrivenTrips for the trips that the user drove.
 *
 * The two tools share the code and not the start of the query. Each tool gives its own relation of its user:
 * `trips()` or `drivenTrips()`. So a tool cannot read the trips of the other role, and the model never selects the
 * role: the tool set of the channel does (ADR 0020).
 *
 * The tool validates each argument as a controller validates a request: a status must be a TripStatus, the limit
 * must be between 1 and the page size of the API, and `from` and `to` must be dates. A wrong argument throws
 * ValidationException, and the SDK returns the messages to the model as the tool result.
 *
 * The result is a table that is made for the model (TripList, ADR 0019). Its header has the count of the trips
 * that match and the sum of the final fares of the completed ones, from the database on the whole filter.
 */
trait ListsTrips
{
    /** The most trips in one result: the page size of the trips API. */
    public const int MaxLimit = 20;

    /** The trips in a result when the model gives no limit. */
    public const int DefaultLimit = 5;

    /**
     * The most characters of a result: a full page of trips with the longest values, and a margin. A test holds
     * it. The tool does not cut a longer result: the limit and the pages keep the size.
     */
    public const int MaxResultCharacters = 2_400;

    public function __construct(private readonly User $user) {}

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->enum(TripStatus::class)
                ->description('Only the trips with this status. Without it, the trips of each status.'),
            'from' => $schema->string()
                ->format('date')
                ->description('Only the trips requested on this date or after it, YYYY-MM-DD, in the time zone of the user.'),
            'to' => $schema->string()
                ->format('date')
                ->description('Only the trips requested on this date or before it, YYYY-MM-DD, in the time zone of the user.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MaxLimit)
                ->description('How many trips to return, from 1 to '.self::MaxLimit.'. Without it, '.self::DefaultLimit.'.'),
            'page' => $schema->integer()
                ->min(1)
                ->description('The page of the list, from 1: page 2 gives the trips after the trips of page 1. Without it, 1.'),
        ];
    }

    /**
     * @throws ValidationException when an argument is not one that Oktopus accepts
     */
    public function handle(Request $request): string
    {
        $arguments = $request->validate([
            'status' => ['nullable', Rule::enum(TripStatus::class)],
            ...DateRange::rules(),
            'limit' => ['nullable', 'integer', 'between:1,'.self::MaxLimit],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'status.enum' => 'The status must be one of: '.implode(', ', array_column(TripStatus::cases(), 'value')).'.',
            'from.date_format' => 'The from date must be a date in the form YYYY-MM-DD.',
            'to.date_format' => 'The to date must be a date in the form YYYY-MM-DD.',
        ]);

        $timezone = $this->user->getTimezone();
        $range = DateRange::fromArguments($arguments, $timezone);
        $status = $arguments['status'] ?? null;

        $query = $range->apply($this->trips()->getQuery(), 'created_at')
            ->when($status, fn (Builder $query, string $status) => $query->where('status', $status));

        $page = new Page((int) ($arguments['page'] ?? 1), (int) ($arguments['limit'] ?? self::DefaultLimit), (clone $query)->count());
        $filter = self::filter($status, $range);

        if ($page->matching === 0) {
            return 'The user has no trip that matches. Filter: '.($filter ?? 'none, '.$this->everyTrip()).'.';
        }

        $trips = (clone $query)->with('payments')->latest('id')->forPage($page->number, $page->size)->get();

        if ($trips->isEmpty()) {
            return $page->afterTheLast('Trips');
        }

        $completed = (clone $query)->where('status', TripStatus::Completed);
        $finalFares = (clone $completed)->toBase()
            ->selectRaw('currency, count(*) as trips, coalesce(sum(final_fare), 0) as final_fares')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();

        return (new TripList(
            trips: array_values($trips->map(fn (Trip $trip): array => Trip::transformer()->transform($trip))->all()),
            page: $page,
            filter: $filter ?? 'none, '.$this->everyTrip(),
            completed: (int) $finalFares->sum('trips'),
            finalFares: array_values($finalFares->map(fn (object $sum): array => Money::fromInt((string) $sum->final_fares, new Currency($sum->currency))->transform())->all()),
            notFullyPaid: $completed->whereNotFullyPaid()->count(),
            timezone: $timezone,
        ))->text();
    }

    /**
     * The trips of the role of the tool: the start of each query of the tool.
     *
     * @return HasMany<Trip, User>
     */
    abstract protected function trips(): HasMany;

    /**
     * The trips of the role in the words of a header, for a list without a filter: "each trip of the user".
     */
    abstract protected function everyTrip(): string;

    /**
     * The filter in words, for the header; null without a filter.
     */
    private static function filter(?string $status, DateRange $range): ?string
    {
        $parts = array_filter([
            $status === null ? null : "status {$status}",
            $range->describe() === null ? null : 'requested '.$range->describe(),
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }
}
