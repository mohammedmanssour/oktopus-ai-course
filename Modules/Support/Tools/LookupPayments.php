<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Billing\Enums\PaymentStatus;
use Modules\Billing\Models\Payment;
use Modules\Users\Models\User;

/**
 * Lists the payments of the user for SupportAgent, newest first, with the trip of each one, for the questions
 * about a charge, a reserved amount, or a card that name no trip.
 *
 * The tool starts at the user (ADR 0014). A payment has no user id: it belongs to a trip, and the trip to a
 * rider. So the query starts at the trips of the user, `$this->user->trips()`, and reads the payments of those
 * trips and no other. The user comes from the action that builds the agent, never from the model and never
 * from auth(). The model writes the arguments, and the tool validates each one, as ListTrips does.
 *
 * The result is the JSON of the payment transformer, which the API gives the rider for each payment of a trip,
 * plus the id of the trip. The refunds are an include for admins: a rider does not see them in the API, so the
 * model does not see them here.
 */
final class LookupPayments implements Tool
{
    /** The most payments in one result: the page size of the API. */
    public const int MaxLimit = 20;

    /** The payments in a result when the model gives no limit. */
    public const int DefaultLimit = 5;

    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns, when to call it, and
     * which tool to call for one trip.
     */
    public function description(): string
    {
        return 'Lists the payments of the user, newest first: for each payment the amount, the status, the time, and the id '
            .'of its trip. Amounts are in "decimal" with their "currency". Times are in UTC. Call it when the user asks about '
            .'a charge, a reserved amount, or a card, and names no trip. For the payments of one trip, call LookupTrip with the '
            .'id of the trip: it has them. For the trips of the user, call ListTrips. Refunds are not in the list: an admin '
            .'decides and sees them.';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->enum(PaymentStatus::class)
                ->description('Only the payments with this status. Without it, the payments of each status.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MaxLimit)
                ->description('How many payments to return, from 1 to '.self::MaxLimit.'. Without it, '.self::DefaultLimit.'.'),
        ];
    }

    /**
     * @throws ValidationException when an argument is not one that Oktopus accepts
     */
    public function handle(Request $request): string
    {
        $arguments = $request->validate([
            'status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'limit' => ['nullable', 'integer', 'between:1,'.self::MaxLimit],
        ], [
            'status.enum' => 'The status must be one of: '.implode(', ', array_column(PaymentStatus::cases(), 'value')).'.',
        ]);

        $payments = Payment::query()
            ->whereIn('trip_id', $this->user->trips()->select('id'))
            ->when($arguments['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->latest('id')
            ->limit((int) ($arguments['limit'] ?? self::DefaultLimit))
            ->get();

        if ($payments->isEmpty()) {
            return 'The user has no payment that matches.';
        }

        return fractal()
            ->collection($payments)
            ->transformWith(fn (Payment $payment): array => [...Payment::transformer()->transform($payment), 'trip_id' => $payment->trip_id])
            ->toJson();
    }
}
