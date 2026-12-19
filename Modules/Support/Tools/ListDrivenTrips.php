<?php

namespace Modules\Support\Tools;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Ai\Contracts\Tool;
use Modules\Support\Tools\Concerns\ListsTrips;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;

/**
 * Lists the trips that the user drove, as a driver, for SupportAgent, newest first, when the task names no trip id.
 *
 * The tool starts at the user, as TripsController::index() of the driver API does: `$this->user->drivenTrips()`.
 * It is a second tool, and not an argument of ListTrips: with a role argument, the model selects the role, and a
 * rider gets the trips that they drove in the user app. Only the tool set of the driver app has this tool (ADR
 * 0020).
 *
 * The driver API gives the rider of each trip. The result does not: a question of a driver about a trip needs the
 * trip, not the name of the rider. The rows come from the trip transformer without its includes.
 */
final class ListDrivenTrips implements Tool
{
    use ListsTrips;

    /**
     * The model reads this text with the instructions: it says what the tool returns, when to call it, and
     * which tool to call next.
     */
    public function description(): string
    {
        return 'Lists the trips that the user drove as a driver, newest first, as a table: for each trip the id, the request time, '
            .'the status, the estimate, the final fare, and the paid state. The header gives the count of the trips that match, '
            .'the page, and the sum of the final fares of the completed trips that match, on all pages. For the trips of a '
            .'period, give from and to. Call it when the driver asks about a trip and the task names no trip id, or asks about '
            .'more than one trip. Then call LookupDrivenTrip with the id of the trip the driver means.';
    }

    /**
     * @return HasMany<Trip, User>
     */
    protected function trips(): HasMany
    {
        return $this->user->drivenTrips();
    }

    protected function everyTrip(): string
    {
        return 'each trip that the user drove';
    }
}
