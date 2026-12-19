<?php

namespace Modules\Support\Tools\Results;

use Carbon\CarbonInterface;

/**
 * The result of LookupTrip: one trip of the user with its payments, as lines that are made for the model
 * (ADR 0019).
 *
 * The values come from the arrays of the trip transformer and of the payment transformer, the arrays that the
 * API gives the rider. The text has what the questions about one trip need:
 *
 * - the times of the request, the match, the departure, the pickup, and the completion, for "I waited";
 * - the distance and the predicted time of the estimate, and the real time from the pickup to the completion,
 *   for "the final fare is above the estimate": the rule of the fare compares the two times;
 * - the estimate, the final fare, the paid state, and the cancellation with its reason;
 * - the payments, newest first, with the amount, the status, and the time of each.
 *
 * The coordinates and the city are not in it: the model cannot name a place from four numbers, and Oktopus has
 * one city. A value that the trip does not have yet is not a line.
 *
 * The detail of a trip that the user drove has no payments: the payments are the data of the rider, and the
 * driver API does not give them. Its payments are null, and the result has no line about payments.
 */
final readonly class TripDetail
{
    /** The most payments in the result. A trip with more says how many it has: the result is never cut without a word. */
    public const int MaxPayments = 10;

    /**
     * @param  array<string, mixed>  $trip  the array of TripTransformer::transform()
     * @param  ?list<array<string, mixed>>  $payments  the array of PaymentTransformer::transform() of each payment, newest first, at most MaxPayments; null for a result without payments
     * @param  int  $allPayments  the payments of the trip, also the ones that are not in the list
     */
    public function __construct(
        private array $trip,
        private ?array $payments,
        private int $allPayments,
        private string $timezone,
    ) {}

    public function text(): string
    {
        $trip = $this->trip;
        $currencies = [$trip['estimate']['currency'], ...array_map(fn (array $payment): string => $payment['currency'], $this->payments ?? [])];

        $lines = [
            "Trip {$trip['id']}. Status: {$trip['status']}.",
            Format::unitsLine($currencies, $this->timezone),
            ...$this->times(),
            'Distance of the route at the request: '.Format::distance($trip['distance_metres']).'.',
            'Predicted time: '.($trip['predicted_seconds'] === null ? 'none' : Format::duration($trip['predicted_seconds'])).'.',
        ];

        if ($trip['picked_up_at'] instanceof CarbonInterface && $trip['completed_at'] instanceof CarbonInterface) {
            $lines[] = 'Real time from the pickup to the completion: '.Format::duration((int) $trip['picked_up_at']->diffInSeconds($trip['completed_at'])).'.';
        }

        $lines[] = 'Estimate: '.Format::amount($trip['estimate']).($trip['estimate_is_approximate']
            ? '. It is approximate: the maps provider gave no route, so it used the straight-line distance.'
            : '.');
        $lines[] = 'Final fare: '.match (true) {
            $trip['final_fare'] !== null => Format::amount($trip['final_fare']).', '.self::paidState($trip),
            $trip['cancelled_at'] !== null => 'none, the trip was cancelled',
            default => 'none yet, the trip is not completed',
        }.'.';

        if ($trip['cancellation_reason'] !== null) {
            $lines[] = "Cancellation reason: {$trip['cancellation_reason']['code']}.";
        }

        if ($this->payments === null) {
            return implode("\n", $lines);
        }

        return implode("\n", [...$lines, '', ...$this->paymentLines()]);
    }

    /**
     * One line for each time that the trip has, in the sequence of the trip.
     *
     * @return list<string>
     */
    private function times(): array
    {
        $times = [
            'Requested' => 'created_at',
            'Accepted by a driver' => 'matched_at',
            'Driver left for the pickup' => 'departed_at',
            'Picked up' => 'picked_up_at',
            'Completed' => 'completed_at',
            'Cancelled' => 'cancelled_at',
        ];

        $lines = [];

        foreach ($times as $label => $key) {
            if ($this->trip[$key] !== null) {
                $lines[] = "{$label}: ".Format::time($this->trip[$key], $this->timezone).'.';
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function paymentLines(): array
    {
        if ($this->payments === null || $this->payments === []) {
            return ['Payments: none.'];
        }

        $header = count($this->payments) === $this->allPayments
            ? sprintf('Payments: %d, newest first.', $this->allPayments)
            : sprintf('Payments: %d. The %d newest are below.', $this->allPayments, count($this->payments));

        return [
            $header,
            'time | amount | status',
            ...array_map(fn (array $payment): string => Format::row([
                Format::time($payment['created_at'], $this->timezone),
                Format::amount($payment['amount']),
                $payment['status'],
            ]), $this->payments),
        ];
    }

    /**
     * @param  array<string, mixed>  $trip
     */
    private static function paidState(array $trip): string
    {
        return match (TripList::paid($trip)) {
            'paid' => 'fully paid',
            'partly' => 'partly paid',
            default => 'not paid',
        };
    }
}
