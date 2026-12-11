<?php

namespace Tests\Feature;

use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Models\AuditEntry;
use Modules\Billing\Enums\PaymentStatus;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\Refund;
use Modules\Trips\Actions\CalculateFare;
use Modules\Trips\Enums\TripStatus;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DemoSeeder::class);
    }

    #[Test]
    public function each_run_writes_the_same_records_and_a_second_run_writes_nothing(): void
    {
        $this->seed(DemoSeeder::class);

        $this->assertSame(43, User::query()->count());
        $this->assertSame(293, Trip::query()->count());
        $this->assertSame(428, Payment::query()->count());
        $this->assertSame(3, Refund::query()->count());
        $this->assertSame(1_605_453, (int) DB::table('trips')->sum('estimate'));
        $this->assertSame(1_396_040, (int) DB::table('trips')->sum('final_fare'));
        $this->assertSame(1_525_479, (int) DB::table('payments')->sum('amount'));
        $this->assertSame(['AED'], DB::table('trips')->distinct()->pluck('currency')->all());
        $this->assertSame('2026-11-30 21:28:00', DB::table('trips')->max('created_at'));
    }

    #[Test]
    public function the_trip_of_layla_to_the_airport_has_a_final_fare_above_its_estimate_and_two_payments(): void
    {
        $layla = User::query()->where('email', 'layla@oktopus.test')->firstOrFail();
        $trip = $layla->trips()->where('distance_metres', 34_200)->firstOrFail();

        $this->assertSame('9040', $trip->estimate->getAmount());
        $this->assertSame('10090', $trip->final_fare?->getAmount());
        $this->assertTrue($trip->is_fully_paid);
        $this->assertSame(
            [['9040', PaymentStatus::Succeeded], ['1050', PaymentStatus::Succeeded]],
            $trip->payments()->oldest('id')->get()->map(fn (Payment $payment): array => [$payment->amount->getAmount(), $payment->status])->all(),
        );
    }

    #[Test]
    public function each_fare_comes_from_the_tariff_of_its_trip(): void
    {
        $trips = Trip::query()->with('tariff')->get();
        $completed = $trips->where('status', TripStatus::Completed);

        $this->assertCount(244, $completed);

        foreach ($trips as $trip) {
            $this->assertTrue(
                $trip->estimate->equals(CalculateFare::make()->handle($trip->tariff, $trip->distance_metres, $trip->predicted_seconds)),
                "The estimate of trip {$trip->id} is not the fare of its tariff.",
            );
        }

        foreach ($completed as $trip) {
            $seconds = (int) $trip->picked_up_at?->diffInSeconds($trip->completed_at);

            $this->assertTrue(
                (bool) $trip->final_fare?->equals(CalculateFare::make()->handle($trip->tariff, $trip->distance_metres, $seconds)),
                "The final fare of trip {$trip->id} is not the fare of its tariff.",
            );
        }
    }

    #[Test]
    public function only_the_three_named_trips_are_not_fully_paid_and_each_is_the_last_trip_of_its_rider(): void
    {
        $unpaid = Trip::query()->whereNotFullyPaid()->with('rider')->oldest('id')->get();

        $this->assertSame(
            ['sara@oktopus.test', 'yusuf@oktopus.test', 'dina@oktopus.test'],
            $unpaid->map(fn (Trip $trip): string => $trip->rider->email)->all(),
        );

        foreach ($unpaid as $trip) {
            $this->assertSame($trip->id, $trip->rider->trips()->max('id'));
        }
    }

    #[Test]
    public function no_user_is_in_two_trips_at_once(): void
    {
        $never = '2027-01-01 00:00:00';

        $overlaps = DB::table('trips as a')
            ->join('trips as b', 'a.id', '<', 'b.id')
            ->whereRaw('(a.rider_id in (b.rider_id, b.driver_id) or a.driver_id in (b.rider_id, b.driver_id))')
            ->whereRaw('a.created_at < coalesce(b.completed_at, b.cancelled_at, ?)', [$never])
            ->whereRaw('b.created_at < coalesce(a.completed_at, a.cancelled_at, ?)', [$never])
            ->count();

        $this->assertSame(0, $overlaps);
    }

    #[Test]
    public function each_refund_is_not_more_than_its_payment_and_has_an_audit_entry_with_a_reason(): void
    {
        foreach (Refund::query()->with('payment.refunds')->get() as $refund) {
            $entry = AuditEntry::query()
                ->where('action', 'refund.created')
                ->where('record_id', $refund->id)
                ->firstOrFail();

            $this->assertSame(PaymentStatus::Succeeded, $refund->payment->status);
            $this->assertTrue($refund->payment->getRefundedAmount()->lessThanOrEqual($refund->payment->amount));
            $this->assertNotEmpty($entry->changes['reason']);
        }
    }

    #[Test]
    public function a_seeded_rider_logs_in_to_the_user_app_with_the_demo_password(): void
    {
        $this->postJson('/api/login', ['email' => 'layla@oktopus.test', 'password' => DemoSeeder::Password])
            ->assertOk()
            ->assertJsonPath('data.name', 'Layla Hassan');
    }
}
