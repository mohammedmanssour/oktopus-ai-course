<?php

namespace Modules\Support\Tools\Results;

/**
 * The result of ListTrips: one page of the trips of the user, as a table that is made for the model (ADR 0019).
 *
 * The rows come from the arrays of the trip transformer, the same arrays that the API gives the rider. So the
 * model reads less than the rider sees, never more: a column that the transformer does not give cannot enter
 * the result. A row has the fields that a question about a list needs: the id for LookupTrip, the request time,
 * the status, the estimate, the final fare, and the paid state. The details of one trip are in TripDetail.
 *
 * The header has the facts of the whole filter, from the database: how many trips match, the page, and the sum
 * of the final fares of the completed trips. A model that copies one number from the header does not add 37
 * amounts from three pages.
 *
 * The text is in the units of Format: no conversion is left to the model.
 */
final readonly class TripList
{
    public const string Columns = 'id | requested | status | estimate | final fare | paid';

    /**
     * @param  list<array<string, mixed>>  $trips  the array of TripTransformer::transform() of each trip of the page, newest first
     * @param  ?string  $filter  the filter in words, "status cancelled, from 2026-10-01 to 2026-10-31"; null for each trip
     * @param  int  $completed  the completed trips that match the filter, on all pages
     * @param  list<array<string, mixed>>  $finalFares  the sum of their final fares, one Money::transform() for each currency
     * @param  int  $notFullyPaid  the completed trips that match the filter and that the payments do not cover
     */
    public function __construct(
        private array $trips,
        private Page $page,
        private ?string $filter,
        private int $completed,
        private array $finalFares,
        private int $notFullyPaid,
        private string $timezone,
    ) {}

    public function text(): string
    {
        $currencies = array_map(fn (array $trip): string => $trip['estimate']['currency'], $this->trips);
        $withCurrency = count(array_unique($currencies)) > 1;

        return implode("\n", [
            $this->page->describe('Trips', count($this->trips)),
            'Filter: '.($this->filter ?? 'none, each trip of the user').'.',
            $this->completedLine(),
            Format::unitsLine($currencies, $this->timezone),
            '',
            self::Columns,
            ...array_map(fn (array $trip): string => $this->row($trip, $withCurrency), $this->trips),
        ]);
    }

    /**
     * "Completed trips that match: 37. Their final fares add up to 1992.91 AED. Not fully paid: 0."
     */
    private function completedLine(): string
    {
        if ($this->completed === 0) {
            return 'Completed trips that match: 0.';
        }

        $sums = implode(' and ', array_map(fn (array $money): string => Format::amount($money, withCurrency: true), $this->finalFares));

        return sprintf('Completed trips that match: %d. Their final fares add up to %s. Not fully paid: %d.', $this->completed, $sums, $this->notFullyPaid);
    }

    /**
     * @param  array<string, mixed>  $trip
     */
    private function row(array $trip, bool $withCurrency): string
    {
        return Format::row([
            $trip['id'],
            Format::time($trip['created_at'], $this->timezone),
            $trip['status'],
            Format::amount($trip['estimate'], $withCurrency),
            Format::amount($trip['final_fare'], $withCurrency),
            self::paid($trip),
        ]);
    }

    /**
     * The paid state of a completed trip in one word. A trip without a final fare owes nothing yet.
     *
     * @param  array<string, mixed>  $trip
     */
    public static function paid(array $trip): string
    {
        return match (true) {
            $trip['final_fare'] === null => Format::None,
            $trip['is_fully_paid'] => 'paid',
            $trip['is_partially_paid'] => 'partly',
            default => 'unpaid',
        };
    }
}
