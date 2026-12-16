<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Trips\Enums\TripStatus;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;

/**
 * Lists the trips of the user for SupportAgent, newest first, when the task names no trip id.
 *
 * The tool starts at the user, as TripsController::index() does: `$this->user->trips()`. The model writes the
 * arguments, and the tool validates each one as a controller validates a request: a status must be a TripStatus,
 * and the limit must be between 1 and the page size of the API. A wrong argument throws ValidationException, and
 * the SDK returns the messages to the model as the tool result, so the model corrects the arguments in the next
 * step. Without the validation, a status that no trip has returns no row, and the model reads "no row" as "the
 * user has no such trip": a false fact in the answer. A limit without a bound makes the result, and the tokens
 * of each step after it, as large as the model decides.
 *
 * The list has pages, as the list of the API has: page 2 gives the trips after the trips of page 1, and a page
 * must be 1 or more. Without pages, the model sees the newest 20 trips of the user and nothing older, and a user
 * with more trips asks about the older ones.
 *
 * The result is the JSON that the API returns to the rider for a list, without the payments: LookupTrip gives the
 * payments of one trip. Module 7 shapes this result for the model.
 */
final class ListTrips implements Tool
{
    /** The most trips in one result: the page size of TripsController::index(). */
    public const int MaxLimit = 20;

    /** The trips in a result when the model gives no limit. */
    public const int DefaultLimit = 5;

    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns, when to call it, and
     * which tool to call next.
     */
    public function description(): string
    {
        return 'Lists the trips of the user, newest first: for each trip the id, the status, the pickup and drop-off points, '
            .'the distance in metres, the predicted time in seconds, the estimate, the times of the request, the pickup and the '
            .'completion, the final fare, and the cancellation. Amounts are in "decimal" with their "currency". Times are in UTC. '
            .'The list has pages: when a page has as many trips as the limit, the next page can have older trips. '
            .'Call it when the user asks about a trip and the task names no trip id, or asks about more than one trip. '
            .'Then call LookupTrip with the id of the trip the user means: it has the payments. '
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
            'limit' => ['nullable', 'integer', 'between:1,'.self::MaxLimit],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'status.enum' => 'The status must be one of: '.implode(', ', array_column(TripStatus::cases(), 'value')).'.',
        ]);

        $trips = $this->user->trips()
            ->with('city')
            ->when($arguments['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->latest('id')
            ->forPage((int) ($arguments['page'] ?? 1), (int) ($arguments['limit'] ?? self::DefaultLimit))
            ->get();

        if ($trips->isEmpty()) {
            return 'The user has no trip that matches.';
        }

        return fractal()
            ->collection($trips)
            ->transformWith(Trip::transformer())
            ->toJson();
    }
}
