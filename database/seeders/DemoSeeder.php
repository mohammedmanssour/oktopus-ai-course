<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Demo\PaymentOutcome;
use Database\Seeders\Demo\PlannedTrip;
use Database\Seeders\Demo\TripOutcome;
use Database\Seeders\Demo\TripPlanner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Audit\Actions\RecordAuditEntry;
use Modules\Billing\database\factories\PaymentFactory;
use Modules\Billing\Models\BillingProfile;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\PaymentMethod;
use Modules\Billing\Models\Refund;
use Modules\Cities\Models\City;
use Modules\Cities\Models\Tariff;
use Modules\Drivers\Actions\ApproveDriverApplication;
use Modules\Drivers\Actions\RejectDriverApplication;
use Modules\Drivers\Enums\DriverStatus;
use Modules\Drivers\Models\DriverApplication;
use Modules\Drivers\Models\DriverPosition;
use Modules\Drivers\Models\DriverStatusChange;
use Modules\Shared\Support\Money;
use Modules\Shared\Support\Percentage;
use Modules\Shared\Support\Point;
use Modules\Trips\Actions\CalculateFare;
use Modules\Trips\database\factories\TripFactory;
use Modules\Trips\Enums\TripCancellationReason;
use Modules\Trips\Models\Trip;
use Modules\Users\Actions\GrantRole;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Money\Currency;

/**
 * The demo data: three months of riders, drivers, trips, payments and refunds in Dubai, for development.
 * It is not setup data, so `app:install` does not run it. Run it with `php artisan db:seed`.
 *
 * Each run writes the same records, with fixed dates. A second run on the same database writes nothing.
 * Each user logs in with the email `{first name}@oktopus.test` and the password in self::Password.
 */
class DemoSeeder extends Seeder
{
    public const string Password = 'password';

    public const string AdminEmail = 'amal@oktopus.test';

    /** Trips requested from this moment use the current tariff. Earlier trips use the old tariff. */
    private const string TariffChange = '2026-10-15 00:00:00';

    /** A driver sends a position every ten seconds. */
    private const int PositionSeconds = 10;

    /**
     * The riders, by first name, with the number of generated trips of each.
     * Omar has the long history. The planner adds the named trips.
     *
     * @var array<string, array{string, int}>
     */
    private const array Riders = [
        'layla' => ['Layla Hassan', 11], 'omar' => ['Omar Khalil', 45], 'sara' => ['Sara Nasser', 7],
        'yusuf' => ['Yusuf Rahman', 6], 'noor' => ['Noor Saleh', 5], 'hana' => ['Hana Aziz', 8],
        'tariq' => ['Tariq Farouk', 8], 'mona' => ['Mona Darwish', 8], 'samir' => ['Samir Qasim', 8],
        'dina' => ['Dina Habib', 8], 'fadi' => ['Fadi Sabbagh', 8], 'rania' => ['Rania Khoury', 8],
        'zaid' => ['Zaid Mubarak', 8], 'lina' => ['Lina Barakat', 8], 'hadi' => ['Hadi Suleiman', 8],
        'maya' => ['Maya Tannous', 8], 'bilal' => ['Bilal Hamdan', 8], 'jana' => ['Jana Issa', 8],
        'nabil' => ['Nabil Shami', 8], 'reem' => ['Reem Zaki', 8], 'adel' => ['Adel Bakr', 8],
        'salma' => ['Salma Fahmy', 8], 'walid' => ['Walid Najjar', 8], 'huda' => ['Huda Karam', 8],
        'imad' => ['Imad Rizk', 8], 'aya' => ['Aya Sharif', 8], 'malik' => ['Malik Ghanem', 8],
        'nadia' => ['Nadia Awad', 8], 'rami' => ['Rami Jaber', 8], 'farah' => ['Farah Odeh', 8],
    ];

    /**
     * The drivers, by first name. Karim is also a rider with trips of his own.
     *
     * @var array<string, array{string, int}>
     */
    private const array Drivers = [
        'karim' => ['Karim Mansour', 6], 'hassan' => ['Hassan Yousef', 0], 'ibrahim' => ['Ibrahim Saad', 0],
        'khalid' => ['Khalid Omran', 0], 'mahmoud' => ['Mahmoud Taha', 0], 'nasser' => ['Nasser Hijazi', 0],
        'rashid' => ['Rashid Kanaan', 0], 'sami' => ['Sami Abboud', 0], 'tamer' => ['Tamer Shehadeh', 0],
        'ziad' => ['Ziad Halabi', 0],
    ];

    /**
     * The applicants, by key: riders who sent a driver application and are not drivers. Majid waits for a decision,
     * and the admin rejected Fares.
     *
     * @var array<string, string>
     */
    private const array Applicants = ['majid' => 'Majid Salameh', 'fares' => 'Fares Dagher'];

    /**
     * The refunds, by the key of the trip: the amount in minor units (null for all of the payment),
     * the hours after the completion, and the reason of the admin.
     *
     * @var array<string, array{?int, int, string}>
     */
    private const array Refunds = [
        'layla-longer-road' => [500, 20, 'The driver took a longer road than necessary.'],
        'yusuf-wrong-dropoff' => [null, 26, 'The driver ended the trip at the wrong drop-off point.'],
        'noor-early-start' => [800, 5, 'The driver recorded the pickup before the rider got in.'],
    ];

    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, list<array{CarbonImmutable, DriverStatus}>> */
    private array $statusChanges = [];

    /** @var list<array{user_id: int, latitude: float, longitude: float, created_at: string}> */
    private array $positions = [];

    private ?string $password = null;

    private User $admin;

    private City $city;

    private Tariff $oldTariff;

    private Tariff $currentTariff;

    /**
     * The emails of the riders, the drivers, and the applicants of the demo data. An eval that needs a user in the
     * database names one of them.
     *
     * @return list<string>
     */
    public static function emails(): array
    {
        return array_map(fn (string $name): string => "{$name}@oktopus.test", array_keys([...self::Riders, ...self::Drivers, ...self::Applicants]));
    }

    public function run(): void
    {
        if (User::query()->where('email', self::AdminEmail)->exists()) {
            return;
        }

        try {
            DB::transaction(function (): void {
                $this->seedCityAndTariffs();
                $this->seedUsers();
                $this->seedTrips();
                $this->seedDriverHistory();
            });
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Dubai, with the tariff of the first six weeks and the current tariff. Amounts are in fils.
     */
    private function seedCityAndTariffs(): void
    {
        $this->at('2026-08-01 08:00:00', function (): void {
            // The city is saved without the factory's own tariff, because a tariff never changes.
            $this->city = City::factory()->make(['name' => 'Dubai']);
            $this->city->save();
            $this->oldTariff = Tariff::factory()->for($this->city)->fares(500, 180, 40, 1_200)->current()->create([
                'currency' => 'AED',
                'platform_fee' => Percentage::fromPercent(20),
            ]);
        });

        $this->at(self::TariffChange, function (): void {
            $this->currentTariff = Tariff::factory()->for($this->city)->fares(600, 200, 50, 1_500)->current()->create([
                'currency' => 'AED',
                'platform_fee' => Percentage::fromPercent(20),
            ]);
        });
    }

    private function seedUsers(): void
    {
        $this->at('2026-08-01 09:00:00', function (): void {
            $this->admin = $this->user('amal', 'Amal Haddad');
            GrantRole::make()->handle($this->admin, Role::Admin);
        });

        $day = CarbonImmutable::parse('2026-08-10 07:00:00');

        foreach (array_keys(self::Drivers) as $index => $key) {
            $this->seedDriver($key, self::Drivers[$key][0], $index, $day->addDays($index));
        }

        foreach (array_keys(self::Riders) as $index => $key) {
            $this->at($day->addDays(intdiv($index, 2))->addHours(3), function () use ($key, $index): void {
                $this->users[$key] = $this->user($key, self::Riders[$key][0]);
                $this->seedPaymentMethod($this->users[$key], $index);
            });
        }

        $this->seedOtherPaymentMethods();
        $this->seedUndecidedApplicants();
    }

    /**
     * A user applies, and the admin approves the application a day later, with an audit entry.
     */
    private function seedDriver(string $key, string $name, int $index, CarbonImmutable $appliedAt): void
    {
        $this->at($appliedAt, function () use ($key, $name, $index): void {
            $this->users[$key] = $this->user($key, $name);
            $this->application($this->users[$key], $index);
        });

        $this->at($appliedAt->addDay(), function () use ($key): void {
            $application = $this->users[$key]->driverApplications()->firstOrFail();
            $original = $application->toAuditableArray();

            ApproveDriverApplication::make()->handle($application, $this->admin);
            RecordAuditEntry::make()->handle($this->admin, 'driver_application.approved', $application, $application->toAuditableArray(), $original);
        });

        $this->statusChanges[$key] = [[$appliedAt->addDays(2), DriverStatus::Online]];

        if (self::Drivers[$key][1] > 0) {
            $this->at($appliedAt->addDays(2), fn () => $this->seedPaymentMethod($this->users[$key], 40 + $index));
        }
    }

    /**
     * Noor has a second payment method. Karim removed his first payment method on 2026-10-10,
     * so his earlier payments are on a removed payment method.
     */
    private function seedOtherPaymentMethods(): void
    {
        $this->at('2026-09-20 10:00:00', fn () => $this->paymentMethod($this->users['noor']->billingProfile()->firstOrFail(), 60));

        $this->at('2026-10-10 19:00:00', function (): void {
            $profile = $this->users['karim']->billingProfile()->firstOrFail();
            $removed = $profile->defaultPaymentMethod()->firstOrFail();

            $this->makeDefault($profile, $this->paymentMethod($profile, 61));
            $removed->delete();
        });
    }

    /**
     * One applicant waits for a decision. The admin rejected one applicant, with an audit entry.
     */
    private function seedUndecidedApplicants(): void
    {
        $this->at('2026-11-28 11:00:00', fn () => $this->application($this->user('majid', self::Applicants['majid']), 20));

        $this->at('2026-11-03 11:00:00', fn () => $this->application($this->users['fares'] = $this->user('fares', self::Applicants['fares']), 21));

        $this->at('2026-11-04 09:30:00', function (): void {
            $application = $this->users['fares']->driverApplications()->firstOrFail();
            $original = $application->toAuditableArray();

            RejectDriverApplication::make()->handle($application, $this->admin, 'The licence image is not readable.');
            RecordAuditEntry::make()->handle($this->admin, 'driver_application.rejected', $application, $application->toAuditableArray(), $original);
        });
    }

    private function seedTrips(): void
    {
        $riders = array_map(fn (array $rider): int => $rider[1], [...self::Riders, ...self::Drivers]);

        foreach ((new TripPlanner)->plan(array_filter($riders), array_keys(self::Drivers)) as $plan) {
            $trip = $this->trip($plan);

            $this->seedPayments($plan, $trip);
            $this->seedRefund($plan, $trip);
            $this->planDriverHistory($plan);
        }
    }

    /**
     * The trip, with the estimate and the final fare that CalculateFare gives for its tariff.
     */
    private function trip(PlannedTrip $plan): Trip
    {
        $tariff = $plan->requestedAt->lt(self::TariffChange) ? $this->oldTariff : $this->currentTariff;

        return $this->tripFactory($plan)->createOne([
            'rider_id' => $this->users[$plan->rider]->id,
            'driver_id' => $plan->driver ? $this->users[$plan->driver]->id : null,
            'city_id' => $this->city->id,
            'tariff_id' => $tariff->id,
            'pickup' => $plan->pickup,
            'dropoff' => $plan->dropoff,
            'distance_metres' => $plan->metres,
            'predicted_seconds' => $plan->predictedSeconds,
            'estimate' => CalculateFare::make()->handle($tariff, $plan->metres, $plan->predictedSeconds),
            'estimate_is_approximate' => $plan->isApproximate(),
            'matched_at' => $plan->matchedAt,
            'departed_at' => $plan->departedAt,
            'picked_up_at' => $plan->pickedUpAt,
            'completed_at' => $plan->completedAt,
            'cancelled_at' => $plan->cancelledAt,
            'final_fare' => $plan->completedAt ? CalculateFare::make()->handle($tariff, $plan->metres, $plan->actualSeconds) : null,
            'created_at' => $plan->requestedAt,
            'updated_at' => $plan->endedAt(),
        ]);
    }

    private function tripFactory(PlannedTrip $plan): TripFactory
    {
        $factory = Trip::factory();

        return match ($plan->outcome) {
            TripOutcome::Completed => $factory->completed(),
            TripOutcome::Requested => $factory->requested(),
            TripOutcome::Matched => $factory->matched(),
            TripOutcome::EnRoute => $factory->enRoute(),
            TripOutcome::InProgress => $factory->inProgress(),
            TripOutcome::NoDriverAccepted => $factory->cancelled(),
            TripOutcome::RiderCancelledBeforeMatch, TripOutcome::RiderCancelledAfterMatch => $factory->cancelled()->state(['cancellation_reason' => TripCancellationReason::RiderCancelled]),
            TripOutcome::DriverCancelled => $factory->cancelled()->state(['cancellation_reason' => TripCancellationReason::DriverCancelled]),
        };
    }

    /**
     * The payments that the trip leaves in Oktopus.
     *
     * A match authorizes the estimate. A cancellation releases it. A completion charges the final fare:
     * the authorized payment pays the final fare when it is not more than the estimate; when it is more,
     * the authorized payment pays the estimate and a second payment pays the rest.
     */
    private function seedPayments(PlannedTrip $plan, Trip $trip): void
    {
        if ($plan->payment === PaymentOutcome::AuthorizationFailed || $plan->payment === PaymentOutcome::AuthorizationCancelled) {
            $at = $plan->requestedAt->addMinute();
            $factory = $plan->payment === PaymentOutcome::AuthorizationFailed ? Payment::factory()->failed() : Payment::factory()->cancelled();
            $this->payment($factory, $trip, $trip->estimate, $at, $at);

            return;
        }

        if (! $plan->matchedAt) {
            return;
        }

        if ($plan->cancelledAt) {
            $this->payment(Payment::factory()->released(), $trip, $trip->estimate, $plan->matchedAt, $plan->cancelledAt);

            return;
        }

        if (! $plan->completedAt || ! $trip->final_fare) {
            $this->payment(Payment::factory()->authorized(), $trip, $trip->estimate, $plan->matchedAt, $plan->matchedAt);

            return;
        }

        $first = $trip->final_fare->lessThan($trip->estimate) ? $trip->final_fare : $trip->estimate;
        $rest = $trip->final_fare->subtract($first);
        $charged = $plan->payment === PaymentOutcome::ChargeFailed ? Payment::factory()->failed() : Payment::factory()->succeeded();

        $this->payment($charged, $trip, $first, $plan->matchedAt, $plan->completedAt);

        if ($rest->isPositive()) {
            $this->payment(match ($plan->payment) {
                PaymentOutcome::ChargeFailed, PaymentOutcome::RestFailed => Payment::factory()->failed(),
                PaymentOutcome::RestPending => Payment::factory(),
                default => Payment::factory()->succeeded(),
            }, $trip, $rest, $plan->completedAt, $plan->completedAt);
        }
    }

    /**
     * A payment on the payment method that was the rider's default at that time.
     */
    private function payment(PaymentFactory $factory, Trip $trip, Money $amount, CarbonImmutable $createdAt, CarbonImmutable $updatedAt): Payment
    {
        $paymentMethod = PaymentMethod::withTrashed()
            ->whereRelation('billingProfile', 'user_id', $trip->rider_id)
            ->where('created_at', '<=', $createdAt)
            ->where(fn ($query) => $query->whereNull('deleted_at')->orWhere('deleted_at', '>', $createdAt))
            ->oldest('id')
            ->firstOrFail();

        return $factory->createOne([
            'trip_id' => $trip->id,
            'billing_profile_id' => $paymentMethod->billing_profile_id,
            'payment_method_id' => $paymentMethod->id,
            'amount' => $amount,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ]);
    }

    /**
     * The admin refunds a part or all of the first payment of the trip, with an audit entry that holds the reason.
     */
    private function seedRefund(PlannedTrip $plan, Trip $trip): void
    {
        if (! isset(self::Refunds[$plan->key]) || ! $plan->completedAt) {
            return;
        }

        [$amount, $hoursLater, $reason] = self::Refunds[$plan->key];
        $payment = $trip->payments()->oldest('id')->firstOrFail();

        $this->at($plan->completedAt->addHours($hoursLater), function () use ($payment, $amount, $reason): void {
            $refund = Refund::factory()->create([
                'payment_id' => $payment->id,
                'amount' => $amount === null ? $payment->amount : $this->money($amount),
            ]);

            RecordAuditEntry::make()->handle($this->admin, 'refund.created', $refund, [...$refund->toAuditableArray(), 'reason' => $reason]);
        });
    }

    /**
     * The status changes and the positions that the trip adds to the history of its driver.
     *
     * The driver is busy from the match to the end of the trip. From the departure, the driver sends a
     * position every ten seconds: first on the way to the pickup point, then on the way to the drop-off point.
     */
    private function planDriverHistory(PlannedTrip $plan): void
    {
        if (! $plan->driver || ! $plan->matchedAt) {
            return;
        }

        $this->statusChanges[$plan->driver][] = [$plan->matchedAt, DriverStatus::Busy];

        if (! $plan->outcome->isOpen()) {
            $this->statusChanges[$plan->driver][] = [$plan->endedAt(), DriverStatus::Online];
        }

        if (! $plan->departedAt) {
            return;
        }

        $end = CarbonImmutable::parse(TripPlanner::End);
        $driverId = $this->users[$plan->driver]->id;
        $start = Point::fromArray([
            'latitude' => $plan->pickup->latitude + TripPlanner::number("start-latitude:{$plan->key}", -12, 12) / 1_000,
            'longitude' => $plan->pickup->longitude + TripPlanner::number("start-longitude:{$plan->key}", -12, 12) / 1_000,
        ]);

        $this->planPositions($plan->key, $driverId, $start, $plan->pickup, $plan->departedAt, $plan->pickedUpAt ?? $end, $plan->pickedUpAt === null);

        if ($plan->pickedUpAt) {
            $this->planPositions($plan->key, $driverId, $plan->pickup, $plan->dropoff, $plan->pickedUpAt, $plan->completedAt ?? $end, $plan->completedAt === null);
        }
    }

    /**
     * Positions on the line between two points, with a small move to the side from the key.
     * A drive that is not complete at the end of the demo period stops at the middle of the line.
     */
    private function planPositions(string $key, int $driverId, Point $from, Point $to, CarbonImmutable $startedAt, CarbonImmutable $endedAt, bool $stopsHalfway): void
    {
        $steps = max(1, intdiv((int) $startedAt->diffInSeconds($endedAt), self::PositionSeconds));
        $share = $stopsHalfway ? 0.5 : 1.0;

        for ($step = 0; $step <= $steps; $step++) {
            $progress = $share * $step / $steps;
            $drift = TripPlanner::number("drift:{$key}:{$driverId}:{$startedAt->timestamp}:{$step}", -30, 30) / 100_000;

            $this->positions[] = [
                'user_id' => $driverId,
                'latitude' => round($from->latitude + ($to->latitude - $from->latitude) * $progress + $drift, 7),
                'longitude' => round($from->longitude + ($to->longitude - $from->longitude) * $progress - $drift, 7),
                'created_at' => $startedAt->addSeconds($step * self::PositionSeconds)->toDateTimeString(),
            ];
        }
    }

    /**
     * Writes the status history and the position history of each driver, oldest first.
     * A driver with no open trip and an even place in the list goes offline an hour before the end.
     */
    private function seedDriverHistory(): void
    {
        foreach (array_keys(self::Drivers) as $index => $key) {
            $changes = $this->statusChanges[$key];
            usort($changes, fn (array $a, array $b): int => $a[0] <=> $b[0]);

            if ($index % 2 === 0 && array_last($changes)[1] === DriverStatus::Online) {
                $changes[] = [CarbonImmutable::parse(TripPlanner::End)->subHour(), DriverStatus::Offline];
            }

            $previous = null;

            foreach ($changes as [$changedAt, $status]) {
                $previous = DriverStatusChange::factory()->create([
                    'user_id' => $this->users[$key]->id,
                    'previous_id' => $previous?->id,
                    'status' => $status,
                    'created_at' => $changedAt,
                ]);
            }
        }

        // The position history is the one place with no factory: it has about 30,000 rows.
        foreach (array_chunk($this->positions, 1_000) as $rows) {
            DriverPosition::query()->insert($rows);
        }
    }

    private function user(string $key, string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => "{$key}@oktopus.test",
            'password' => $this->password ??= Hash::make(self::Password),
            'timezone' => 'Asia/Dubai',
            'profile_picture' => null,
            'bio' => null,
            'remember_token' => null,
        ]);
    }

    private function application(User $user, int $index): DriverApplication
    {
        return DriverApplication::factory()->create([
            'user_id' => $user->id,
            'vehicle_plate' => sprintf('D%05d', 41_000 + $index * 137),
            'licence_number' => sprintf('LIC%06d', 500_100 + $index * 211),
            'licence_expires_at' => '2029-12-31',
            'licence_image' => sprintf('demo/licence-%02d.jpg', $index + 1),
        ]);
    }

    /**
     * A billing profile with one payment method, which is its default.
     */
    private function seedPaymentMethod(User $user, int $index): void
    {
        $profile = BillingProfile::factory()->create(['user_id' => $user->id]);

        $this->makeDefault($profile, $this->paymentMethod($profile, $index));
    }

    private function paymentMethod(BillingProfile $profile, int $index): PaymentMethod
    {
        return PaymentMethod::factory()->for($profile)->create([
            'provider_reference' => sprintf('pm_demo_%03d', $index),
            'brand' => ['visa', 'mastercard', 'amex'][$index % 3],
            'last4' => sprintf('%04d', 1_000 + $index * 173 % 9_000),
            'exp_month' => 1 + $index % 12,
            'exp_year' => 2028 + $index % 3,
        ]);
    }

    private function makeDefault(BillingProfile $profile, PaymentMethod $paymentMethod): void
    {
        $profile->default_payment_method_id = $paymentMethod->id;
        $profile->pm_type = $paymentMethod->brand;
        $profile->pm_last_four = $paymentMethod->last4;
        $profile->save();
    }

    private function money(int $minorUnits): Money
    {
        return Money::fromInt($minorUnits, new Currency('AED'));
    }

    /**
     * Runs the callback at the given time, so each `now()` and each timestamp inside it is that time.
     */
    private function at(CarbonImmutable|string $time, Closure $callback): void
    {
        Carbon::setTestNow($time);
        $callback();
    }
}
