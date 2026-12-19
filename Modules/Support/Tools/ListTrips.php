<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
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
 * Lists the trips of the user for SupportAgent, newest first, when the task names no trip id.
 *
 * The tool starts at the user, as TripsController::index() does: `$this->user->trips()`. The model writes the
 * arguments, and the tool validates each one as a controller validates a request: a status must be a TripStatus,
 * the limit must be between 1 and the page size of the API, and `from` and `to` must be dates. A wrong argument
 * throws ValidationException, and the SDK returns the messages to the model as the tool result, so the model
 * corrects the arguments in the next step. Without the validation, a status that no trip has returns no row, and
 * the model reads "no row" as "the user has no such trip": a false fact in the answer. A limit without a bound
 * makes the result, and the tokens of each step after it, as large as the model decides.
 *
 * The list has pages, as the list of the API has, and a date range in the time zone of the user. A question
 * about October reads the trips of October, not each page.
 *
 * The result is a table that is made for the model (TripList, ADR 0019), from the arrays of the trip
 * transformer. Its header has the count of the trips that match and the sum of the final fares of the completed
 * ones, from the database on the whole filter, not on the page.
 */
final class ListTrips implements Tool
{
    /** The most trips in one result: the page size of TripsController::index(). */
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
     * The model reads this text with the instructions: it says what the tool returns, when to call it, and
     * which tool to call next.
     */
    public function description(): string
    {
        return 'Lists the trips of the user, newest first, as a table: for each trip the id, the request time, the status, '
            .'the estimate, the final fare, and the paid state. The header gives the count of the trips that match, the page, '
            .'and the sum of the final fares of the completed trips that match, on all pages: for a total, take the sum from '
            .'the header. For the trips of a period, give from and to. '
            .'Call it when the user asks about a trip and the task names no trip id, or asks about more than one trip. '
            .'Then call LookupTrip with the id of the trip the user means: it has the times, the distance, and the payments. '
            .'When the user asks about a charge, a reserved amount, or a card, and names no trip, call LookupPayments instead.';
    }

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

        $query = $range->apply($this->user->trips()->getQuery(), 'created_at')
            ->when($status, fn (Builder $query, string $status) => $query->where('status', $status));

        $page = new Page((int) ($arguments['page'] ?? 1), (int) ($arguments['limit'] ?? self::DefaultLimit), (clone $query)->count());

        if ($page->matching === 0) {
            return 'The user has no trip that matches. Filter: '.(self::filter($status, $range) ?? 'none, each trip of the user').'.';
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
            filter: self::filter($status, $range),
            completed: (int) $finalFares->sum('trips'),
            finalFares: array_values($finalFares->map(fn (object $sum): array => Money::fromInt((string) $sum->final_fares, new Currency($sum->currency))->transform())->all()),
            notFullyPaid: $completed->whereNotFullyPaid()->count(),
            timezone: $timezone,
        ))->text();
    }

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
