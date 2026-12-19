<?php

namespace Modules\Support\Tools;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Ai\Contracts\Tool;
use Modules\Support\Tools\Concerns\ListsTrips;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;

/**
 * Lists the trips that the user requested, as a rider, for SupportAgent, newest first, when the task names no trip
 * id.
 *
 * The tool starts at the user, as TripsController::index() of the rider API does: `$this->user->trips()`. A user
 * who also drives for Oktopus does not see the trips that they drove here: ListDrivenTrips lists those, and only
 * the tool set of the driver app has it (ADR 0020).
 *
 * The arguments, the validation, the pages, the period, and the table with its header are in ListsTrips, the same
 * for the two roles. Without the validation, a status that no trip has returns no row, and the model reads "no
 * row" as "the user has no such trip": a false fact in the answer.
 */
final class ListTrips implements Tool
{
    use ListsTrips;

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
     * @return HasMany<Trip, User>
     */
    protected function trips(): HasMany
    {
        return $this->user->trips();
    }

    protected function everyTrip(): string
    {
        return 'each trip of the user';
    }
}
