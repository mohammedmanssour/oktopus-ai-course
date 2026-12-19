<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Billing\Models\Refund;
use Modules\Support\Tools\Results\RefundList;
use Modules\Users\Models\User;

/**
 * Reads the refunds of one trip of the user for a draft answer: the amount, the time, and whether the payment
 * provider confirmed each refund.
 *
 * The tool starts at the user (ADR 0014): `$this->user->trips()`, the trips that the writer requested as a rider.
 * A refund has no user id: it belongs to a payment, the payment to a trip, and the trip to its rider.
 *
 * A rider does not see refunds in the API: the refunds include is for an admin. So the tool is only in the tool set
 * of a draft answer from the user app, which an admin reads before the writer gets it (ADR 0020). A chat never has
 * it, and ToolSetTest holds that.
 */
final class LookupRefunds implements Tool
{
    /** The most characters of a result: a trip with ten refunds, and a margin. A test holds it. */
    public const int MaxResultCharacters = 900;

    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns and when to call it.
     */
    public function description(): string
    {
        return 'Reads the refunds of one trip of the user by the id of the trip: the time, the payment, the amount, and whether '
            .'the payment provider confirmed each refund. Call it when the support request asks about a refund of a trip. '
            .'It does not say if a refund is right: only an admin decides a refund.';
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
            $trip = $this->user->trips()->findOrFail($tripId);
        } catch (ModelNotFoundException) {
            return "No trip with the id {$tripId} belongs to this user.";
        }

        $refunds = Refund::query()->whereIn('payment_id', $trip->payments()->select('id'))->latest('id')->get();

        return (new RefundList(
            tripId: $trip->id,
            refunds: array_values($refunds->map(fn (Refund $refund): array => Refund::transformer()->transform($refund))->all()),
            timezone: $this->user->getTimezone(),
        ))->text();
    }
}
