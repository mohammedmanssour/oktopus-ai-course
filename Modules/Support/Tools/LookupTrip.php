<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;

/**
 * Reads one trip of the user for SupportAgent, with its payments.
 *
 * The tool starts at the user, as TripsController::show() does: `$this->user->trips()`. The model writes the
 * trip id, and the model is not a credential. A trip of another user and a missing trip give the same sentence,
 * as the API gives the same 404. The user comes from the action that builds the agent, never from the model
 * and never from auth(): in the draft flow, the user of the request is an admin and the trip belongs to the writer.
 *
 * The result is the JSON that the API returns to the rider, through the transformer of the trip. The model sees
 * what the rider sees, and no more.
 */
final class LookupTrip implements Tool
{
    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns and when to call it.
     */
    public function description(): string
    {
        return 'Reads one trip of the user by its id: the status, the pickup and drop-off points, the distance in metres, '
            .'the predicted time in seconds, the estimate, the times of the match, the pickup and the completion, the final fare, '
            .'the cancellation, and the payments with their status. Amounts are in "decimal" with their "currency". Times are in UTC. '
            .'Call it when the task names a trip, before you answer.';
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

    public function handle(Request $request): string
    {
        $tripId = $request->integer('trip_id');

        try {
            $trip = $this->user->trips()->with(['city', 'payments'])->findOrFail($tripId);
        } catch (ModelNotFoundException) {
            return "No trip with the id {$tripId} belongs to this user.";
        }

        return fractal()
            ->item($trip)
            ->transformWith(Trip::transformer())
            ->parseIncludes('payments')
            ->toJson();
    }
}
