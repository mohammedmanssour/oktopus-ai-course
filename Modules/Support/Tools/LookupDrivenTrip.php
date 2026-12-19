<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Support\Tools\Results\TripDetail;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;

/**
 * Reads one trip that the user drove, as a driver, for SupportAgent.
 *
 * The tool starts at the user (ADR 0014): `$this->user->drivenTrips()`. The driver API also shows an open request
 * to each active driver (the scope visibleToDriver()), but a support question of a driver is about a trip that the
 * driver accepted. A trip that the user did not drive and a missing trip give the same sentence.
 *
 * The result is the detail of a trip that is made for the model (TripDetail, ADR 0019), without the payments and
 * without the rider: the payments are the data of the rider, and a question of a driver about a trip needs the
 * times, the distance, the fare, and the cancellation, not the name of the rider.
 */
final class LookupDrivenTrip implements Tool
{
    /**
     * The most characters of a result: a cancelled trip with each time, and a margin. A test holds it.
     */
    public const int MaxResultCharacters = 1_000;

    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns and when to call it.
     */
    public function description(): string
    {
        return 'Reads one trip that the user drove as a driver, by its id: the status, the times of the request, the match, '
            .'the pickup, the completion, and the cancellation, the distance, the predicted time and the real time from the '
            .'pickup to the completion, the estimate, the final fare, and the cancellation reason. It has no data of the rider. '
            .'Call it when the task names a trip, before you answer. When the task names no trip id, call ListDrivenTrips first.';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'trip_id' => $schema->integer()->description('The id of the trip, as the task gives it.')->required(),
        ];
    }

    /**
     * @throws ValidationException when the trip id is not a positive integer
     */
    public function handle(Request $request): string
    {
        $tripId = (int) $request->validate(['trip_id' => ['required', 'integer', 'min:1']])['trip_id'];

        try {
            $trip = $this->user->drivenTrips()->with('payments')->findOrFail($tripId);
        } catch (ModelNotFoundException) {
            return "No trip with the id {$tripId} was driven by this user.";
        }

        return (new TripDetail(
            trip: Trip::transformer()->transform($trip),
            payments: null,
            allPayments: 0,
            timezone: $this->user->getTimezone(),
        ))->text();
    }
}
