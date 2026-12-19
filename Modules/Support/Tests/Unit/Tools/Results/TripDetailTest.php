<?php

namespace Modules\Support\Tests\Unit\Tools\Results;

use Illuminate\Support\Carbon;
use Modules\Support\Tools\Results\TripDetail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TripDetailTest extends TestCase
{
    #[Test]
    public function a_detail_without_payments_has_no_line_about_payments(): void
    {
        $text = (new TripDetail(trip: $this->trip(), payments: null, allPayments: 0, timezone: 'Asia/Dubai'))->text();

        $this->assertStringEndsWith('Final fare: 46.07, fully paid.', $text);
        $this->assertStringNotContainsString('Payments', $text);
    }

    #[Test]
    public function a_completed_trip_has_its_times_the_two_durations_the_fares_and_the_payments(): void
    {
        $text = (new TripDetail(
            trip: $this->trip(),
            payments: [
                $this->payment(1.09, 'succeeded', '2026-11-28 10:24:28'),
                $this->payment(44.98, 'succeeded', '2026-11-28 09:57:06'),
            ],
            allPayments: 2,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertSame(<<<'TEXT'
            Trip 285. Status: completed.
            Amounts are in AED. Times are in the time zone of the user: Asia/Dubai.
            Requested: 2026-11-28 13:56.
            Accepted by a driver: 2026-11-28 13:57.
            Driver left for the pickup: 2026-11-28 13:58.
            Picked up: 2026-11-28 14:07.
            Completed: 2026-11-28 14:24.
            Distance of the route at the request: 15.8 km.
            Predicted time: 14 min 39 s.
            Real time from the pickup to the completion: 16 min 50 s.
            Estimate: 44.98.
            Final fare: 46.07, fully paid.

            Payments: 2, newest first.
            time | amount | status
            2026-11-28 14:24 | 1.09 | succeeded
            2026-11-28 13:57 | 44.98 | succeeded
            TEXT, $text);
    }

    #[Test]
    public function a_cancelled_trip_has_the_time_and_the_reason_of_the_cancellation_and_no_final_fare(): void
    {
        $text = (new TripDetail(
            trip: $this->trip([
                'status' => 'cancelled',
                'departed_at' => null,
                'picked_up_at' => null,
                'completed_at' => null,
                'final_fare' => null,
                'is_fully_paid' => false,
                'cancelled_at' => Carbon::parse('2026-11-28 10:11:00', 'UTC'),
                'cancellation_reason' => ['code' => 'driver_cancelled', 'message' => 'Your driver cancelled the trip. Request a new trip.'],
            ]),
            payments: [$this->payment(44.98, 'released', '2026-11-28 09:57:06')],
            allPayments: 1,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertStringContainsString("Accepted by a driver: 2026-11-28 13:57.\nCancelled: 2026-11-28 14:11.\nDistance", $text);
        $this->assertStringNotContainsString('Picked up', $text);
        $this->assertStringNotContainsString('Real time', $text);
        $this->assertStringContainsString("Final fare: none, the trip was cancelled.\nCancellation reason: driver_cancelled.\n", $text);
        $this->assertStringEndsWith('2026-11-28 13:57 | 44.98 | released', $text);
    }

    #[Test]
    public function an_approximate_estimate_says_why_and_has_no_predicted_time(): void
    {
        $text = (new TripDetail(
            trip: $this->trip(['estimate_is_approximate' => true, 'predicted_seconds' => null]),
            payments: [],
            allPayments: 0,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertStringContainsString("Predicted time: none.\n", $text);
        $this->assertStringContainsString('Estimate: 44.98. It is approximate: the maps provider gave no route, so it used the straight-line distance.', $text);
        $this->assertStringEndsWith("\n\nPayments: none.", $text);
    }

    #[Test]
    public function a_trip_with_more_payments_than_the_list_says_how_many_it_has(): void
    {
        $payments = array_map(fn (int $minute): array => $this->payment(5, 'failed', sprintf('2026-11-28 10:%02d:00', 30 - $minute)), range(1, TripDetail::MaxPayments));

        $text = (new TripDetail(trip: $this->trip(), payments: $payments, allPayments: 14, timezone: 'Asia/Dubai'))->text();

        $this->assertStringContainsString("\nPayments: 14. The 10 newest are below.\ntime | amount | status\n", $text);
        $this->assertSame(TripDetail::MaxPayments, substr_count($text, '| failed'));
    }

    #[Test]
    public function the_result_has_no_coordinates_no_city_and_no_value_of_the_api_form_of_an_amount(): void
    {
        $text = (new TripDetail(trip: $this->trip(), payments: [], allPayments: 0, timezone: 'Asia/Dubai'))->text();

        $this->assertStringNotContainsString('25.0693', $text);
        $this->assertStringNotContainsString('55.23', $text);
        $this->assertStringNotContainsString('Dubai,', $text);
        $this->assertStringNotContainsString('4498', $text);
        $this->assertStringNotContainsString('AED 44.98', $text);
        $this->assertStringNotContainsString('UTC', $text);
    }

    /**
     * A trip as TripTransformer::transform() gives it: trip 285 of the demo data.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function trip(array $changes = []): array
    {
        return [
            'id' => 285,
            'status' => 'completed',
            'pickup' => ['latitude' => 25.0693, 'longitude' => 55.1417],
            'dropoff' => ['latitude' => 25.138, 'longitude' => 55.23],
            'distance_metres' => 15825,
            'predicted_seconds' => 879,
            'estimate' => $this->money(44.98),
            'estimate_is_approximate' => false,
            'matched_at' => Carbon::parse('2026-11-28 09:57:06', 'UTC'),
            'departed_at' => Carbon::parse('2026-11-28 09:58:05', 'UTC'),
            'picked_up_at' => Carbon::parse('2026-11-28 10:07:37', 'UTC'),
            'completed_at' => Carbon::parse('2026-11-28 10:24:27', 'UTC'),
            'final_fare' => $this->money(46.07),
            'is_fully_paid' => true,
            'is_partially_paid' => false,
            'cancelled_at' => null,
            'cancellation_reason' => null,
            'created_at' => Carbon::parse('2026-11-28 09:56:15', 'UTC'),
            ...$changes,
        ];
    }

    /**
     * A payment as PaymentTransformer::transform() gives it.
     *
     * @return array<string, mixed>
     */
    private function payment(float $amount, string $status, string $createdAt): array
    {
        return ['id' => 1, 'currency' => 'AED', 'amount' => $this->money($amount), 'status' => $status, 'created_at' => Carbon::parse($createdAt, 'UTC')];
    }

    /**
     * @return array{raw: string, decimal: float, currency: string, formatted: string}
     */
    private function money(float $decimal): array
    {
        return ['raw' => (string) round($decimal * 100), 'decimal' => $decimal, 'currency' => 'AED', 'formatted' => 'AED '.number_format($decimal, 2)];
    }
}
