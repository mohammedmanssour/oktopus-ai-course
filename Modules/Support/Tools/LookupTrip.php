<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Billing\Models\Payment;
use Modules\Support\Tools\Results\TripDetail;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;

/**
 * Reads one trip of the user for SupportAgent, with its payments.
 *
 * The tool starts at the user (ADR 0014), as TripsController::show() does: `$this->user->trips()`. The model
 * writes the trip id, and the model is not a credential: the id can come from the text of the user, from a
 * tool result, or from nowhere. A trip of another user and a missing trip give the same sentence, as the API
 * gives the same 404: a different sentence tells the model that the trip exists. The user comes from the action
 * that builds the agent, never from the model and never from auth(): in the draft flow, the user of the request
 * is an admin and the trip belongs to the writer.
 *
 * The tool validates its one argument, as each tool does: a trip id that is not a positive integer is a message
 * to the model, not a query for the trip 0.
 *
 * The result is text that is made for the model (TripDetail, ADR 0019), from the arrays of the trip transformer
 * and of the payment transformer: the times in the time zone of the user, the distance in kilometres, the
 * predicted and the real time in minutes, the amounts, and the newest payments. The model sees less than the
 * rider sees, and no more.
 */
final class LookupTrip implements Tool
{
    /**
     * The most characters of a result: a cancelled trip with each time and TripDetail::MaxPayments payments, and a
     * margin. A test holds it.
     */
    public const int MaxResultCharacters = 1_400;

    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns and when to call it.
     */
    public function description(): string
    {
        return 'Reads one trip of the user by its id: the status, the times of the request, the match, the pickup, the completion, '
            .'and the cancellation, the distance, the predicted time and the real time from the pickup to the completion, the estimate, '
            .'the final fare, the cancellation reason, and the payments with their status. '
            .'Call it when the task names a trip, before you answer. When the task names no trip id, call ListTrips first to find the trip. '
            .'When the user asks about a charge or a card and names no trip, call LookupPayments.';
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
            $trip = $this->user->trips()->with('payments')->findOrFail($tripId);
        } catch (ModelNotFoundException) {
            return "No trip with the id {$tripId} belongs to this user.";
        }

        $payments = $trip->payments->sortByDesc('id')->values();

        return (new TripDetail(
            trip: Trip::transformer()->transform($trip),
            payments: array_values($payments->take(TripDetail::MaxPayments)->map(fn (Payment $payment): array => Payment::transformer()->transform($payment))->all()),
            allPayments: $payments->count(),
            timezone: $this->user->getTimezone(),
        ))->text();
    }
}
