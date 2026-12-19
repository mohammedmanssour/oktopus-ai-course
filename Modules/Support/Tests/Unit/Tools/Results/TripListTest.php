<?php

namespace Modules\Support\Tests\Unit\Tools\Results;

use Illuminate\Support\Carbon;
use Modules\Support\Tools\Results\Page;
use Modules\Support\Tools\Results\TripList;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TripListTest extends TestCase
{
    #[Test]
    public function it_gives_the_header_of_the_whole_filter_and_one_row_for_each_trip(): void
    {
        $text = (new TripList(
            trips: [
                $this->trip(285, '2026-11-28 09:56:15', 'completed', 44.98, 46.07, fullyPaid: true),
                $this->trip(266, '2026-11-23 07:21:40', 'cancelled', 82.41, null),
            ],
            page: new Page(1, 2, 45),
            filter: null,
            completed: 37,
            finalFares: [$this->money(1992.91)],
            notFullyPaid: 0,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertSame(<<<'TEXT'
            Trips 1 to 2 of 45 that match, newest first. Page 1 of 23: page 2 has older trips.
            Filter: none, each trip of the user.
            Completed trips that match: 37. Their final fares add up to 1992.91 AED. Not fully paid: 0.
            Amounts are in AED. Times are in the time zone of the user: Asia/Dubai.

            id | requested | status | estimate | final fare | paid
            285 | 2026-11-28 13:56 | completed | 44.98 | 46.07 | paid
            266 | 2026-11-23 11:21 | cancelled | 82.41 | - | -
            TEXT, $text);
    }

    #[Test]
    public function the_last_page_says_that_no_older_trip_matches_and_names_the_filter(): void
    {
        $text = (new TripList(
            trips: [$this->trip(101, '2026-10-02 17:53:00', 'completed', 18.63, 18.5, fullyPaid: true)],
            page: new Page(2, 15, 16),
            filter: 'requested from 2026-10-01 to 2026-10-31',
            completed: 13,
            finalFares: [$this->money(720.26)],
            notFullyPaid: 0,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertStringStartsWith("Trips 16 to 16 of 16 that match, newest first. Page 2 of 2: no older trips match.\nFilter: requested from 2026-10-01 to 2026-10-31.\n", $text);
        $this->assertStringEndsWith("\n101 | 2026-10-02 21:53 | completed | 18.63 | 18.50 | paid", $text);
    }

    #[Test]
    public function a_completed_trip_has_its_paid_state_in_one_word(): void
    {
        $text = (new TripList(
            trips: [
                $this->trip(3, '2026-11-03 10:00:00', 'completed', 20, 25, fullyPaid: true),
                $this->trip(2, '2026-11-02 10:00:00', 'completed', 20, 25, partlyPaid: true),
                $this->trip(1, '2026-11-01 10:00:00', 'completed', 20, 25),
            ],
            page: new Page(1, 5, 3),
            filter: null,
            completed: 3,
            finalFares: [$this->money(75)],
            notFullyPaid: 2,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertStringContainsString('Completed trips that match: 3. Their final fares add up to 75.00 AED. Not fully paid: 2.', $text);
        $this->assertStringContainsString("\n3 | 2026-11-03 14:00 | completed | 20.00 | 25.00 | paid\n2 | 2026-11-02 14:00 | completed | 20.00 | 25.00 | partly\n1 | 2026-11-01 14:00 | completed | 20.00 | 25.00 | unpaid", $text);
    }

    #[Test]
    public function without_a_completed_trip_the_header_has_no_sum(): void
    {
        $text = (new TripList(
            trips: [$this->trip(266, '2026-11-23 07:21:40', 'cancelled', 82.41, null)],
            page: new Page(1, 5, 1),
            filter: 'status cancelled',
            completed: 0,
            finalFares: [],
            notFullyPaid: 0,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertStringContainsString("\nFilter: status cancelled.\nCompleted trips that match: 0.\n", $text);
        $this->assertStringNotContainsString('add up to', $text);
    }

    #[Test]
    public function two_currencies_put_the_currency_at_each_amount(): void
    {
        $text = (new TripList(
            trips: [
                $this->trip(2, '2026-11-02 10:00:00', 'completed', 20, 25, fullyPaid: true, currency: 'USD'),
                $this->trip(1, '2026-11-01 10:00:00', 'completed', 30, 35, fullyPaid: true),
            ],
            page: new Page(1, 5, 2),
            filter: null,
            completed: 2,
            finalFares: [$this->money(35), $this->money(25, 'USD')],
            notFullyPaid: 0,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertStringContainsString('Their final fares add up to 35.00 AED and 25.00 USD.', $text);
        $this->assertStringContainsString("\nEach amount has its currency. Times are in the time zone of the user: Asia/Dubai.\n", $text);
        $this->assertStringContainsString("\n2 | 2026-11-02 14:00 | completed | 20.00 USD | 25.00 USD | paid\n", $text);
    }

    #[Test]
    public function the_time_is_in_the_time_zone_of_the_user_also_across_a_month(): void
    {
        $text = (new TripList(
            trips: [$this->trip(293, '2026-11-30 21:28:00', 'requested', 30, null)],
            page: new Page(1, 5, 1),
            filter: null,
            completed: 0,
            finalFares: [],
            notFullyPaid: 0,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertStringEndsWith("\n293 | 2026-12-01 01:28 | requested | 30.00 | - | -", $text);
    }

    /**
     * A trip as TripTransformer::transform() gives it, with the fields that the list reads and the fields that it
     * must leave out.
     *
     * @return array<string, mixed>
     */
    private function trip(int $id, string $requestedAt, string $status, float $estimate, ?float $finalFare, bool $fullyPaid = false, bool $partlyPaid = false, string $currency = 'AED'): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'pickup' => ['latitude' => 25.0693, 'longitude' => 55.1417],
            'dropoff' => ['latitude' => 25.138, 'longitude' => 55.23],
            'distance_metres' => 15825,
            'predicted_seconds' => 879,
            'estimate' => $this->money($estimate, $currency),
            'estimate_is_approximate' => false,
            'final_fare' => $finalFare === null ? null : $this->money($finalFare, $currency),
            'is_fully_paid' => $fullyPaid,
            'is_partially_paid' => $partlyPaid,
            'created_at' => Carbon::parse($requestedAt, 'UTC'),
        ];
    }

    /**
     * @return array{raw: string, decimal: float, currency: string, formatted: string}
     */
    private function money(float $decimal, string $currency = 'AED'): array
    {
        return ['raw' => (string) round($decimal * 100), 'decimal' => $decimal, 'currency' => $currency, 'formatted' => "{$currency} {$decimal}"];
    }
}
