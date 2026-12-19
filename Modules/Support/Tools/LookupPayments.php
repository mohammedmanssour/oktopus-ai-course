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
use Modules\Support\Tools\Arguments\DateRange;
use Modules\Support\Tools\Results\Page;
use Modules\Support\Tools\Results\PaymentList;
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
 * The list has pages and a date range in the time zone of the user, as ListTrips has. The result is a table that
 * is made for the model (PaymentList, ADR 0019), from the arrays of the payment transformer, which the API gives
 * the rider for each payment of a trip, plus the id of the trip. The refunds are an include for admins: a rider
 * does not see them in the API, so the model does not see them here.
 */
final class LookupPayments implements Tool
{
    /** The most payments in one result: the page size of the API. */
    public const int MaxLimit = 20;

    /** The payments in a result when the model gives no limit. */
    public const int DefaultLimit = 5;

    /**
     * The most characters of a result: a full page of payments with the longest values, and a margin. A test
     * holds it.
     */
    public const int MaxResultCharacters = 1_500;

    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns, when to call it, and
     * which tool to call for one trip.
     */
    public function description(): string
    {
        return 'Lists the payments of the user, newest first, as a table: for each payment the time, the id of its trip, '
            .'the amount, and the status. The header gives the count of the payments that match and the page. For the payments '
            .'of a period, give from and to. Call it when the user asks about a charge, a reserved amount, or a card, and names '
            .'no trip. For the payments of one trip, call LookupTrip with the id of the trip: it has them. For the trips of the '
            .'user, call ListTrips. Refunds are not in the list: an admin decides and sees them.';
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
            'from' => $schema->string()
                ->format('date')
                ->description('Only the payments made on this date or after it, YYYY-MM-DD, in the time zone of the user.'),
            'to' => $schema->string()
                ->format('date')
                ->description('Only the payments made on this date or before it, YYYY-MM-DD, in the time zone of the user.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MaxLimit)
                ->description('How many payments to return, from 1 to '.self::MaxLimit.'. Without it, '.self::DefaultLimit.'.'),
            'page' => $schema->integer()
                ->min(1)
                ->description('The page of the list, from 1: page 2 gives the payments after the payments of page 1. Without it, 1.'),
        ];
    }

    /**
     * @throws ValidationException when an argument is not one that Oktopus accepts
     */
    public function handle(Request $request): string
    {
        $arguments = $request->validate([
            'status' => ['nullable', Rule::enum(PaymentStatus::class)],
            ...DateRange::rules(),
            'limit' => ['nullable', 'integer', 'between:1,'.self::MaxLimit],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'status.enum' => 'The status must be one of: '.implode(', ', array_column(PaymentStatus::cases(), 'value')).'.',
            'from.date_format' => 'The from date must be a date in the form YYYY-MM-DD.',
            'to.date_format' => 'The to date must be a date in the form YYYY-MM-DD.',
        ]);

        $timezone = $this->user->getTimezone();
        $range = DateRange::fromArguments($arguments, $timezone);
        $status = $arguments['status'] ?? null;

        $query = $range->apply(Payment::query()->whereIn('trip_id', $this->user->trips()->select('id')), 'created_at')
            ->when($status, fn (Builder $query, string $status) => $query->where('status', $status));

        $page = new Page((int) ($arguments['page'] ?? 1), (int) ($arguments['limit'] ?? self::DefaultLimit), (clone $query)->count());
        $filter = self::filter($status, $range);

        if ($page->matching === 0) {
            return 'The user has no payment that matches. Filter: '.($filter ?? 'none, each payment of the user').'.';
        }

        $payments = $query->latest('id')->forPage($page->number, $page->size)->get();

        if ($payments->isEmpty()) {
            return $page->afterTheLast('Payments');
        }

        return (new PaymentList(
            payments: array_values($payments->map(fn (Payment $payment): array => [...Payment::transformer()->transform($payment), 'trip_id' => $payment->trip_id])->all()),
            page: $page,
            filter: $filter,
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
            $range->describe() === null ? null : 'made '.$range->describe(),
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }
}
