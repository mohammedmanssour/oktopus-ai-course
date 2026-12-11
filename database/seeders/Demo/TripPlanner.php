<?php

namespace Database\Seeders\Demo;

use Carbon\CarbonImmutable;
use Modules\Shared\Support\Distance;
use Modules\Shared\Support\Point;

/**
 * Plans the trips of the demo data. It reads and writes no database row.
 *
 * Every number comes from the key of a trip, not from chance, so each run plans the same trips.
 * All times are fixed, in UTC, from 2026-09-01 to the end of the demo period.
 *
 * The plan obeys the rules of Oktopus: a rider has one trip at a time, a driver has one trip at a time,
 * a user is never in two trips at once, and a rider with an unpaid trip requests no new trip.
 */
final class TripPlanner
{
    /** The first day of the demo period. */
    public const string Start = '2026-09-01 00:00:00';

    /** The end of the demo period. The open trips are open at this moment. */
    public const string End = '2026-11-30 21:30:00';

    /** The number of days that get generated trips. The last day holds only the named trips. */
    private const int Days = 90;

    /** The seconds that the app searches for a driver before it cancels a requested trip. */
    private const int SearchSeconds = 300;

    /**
     * Places in Dubai, as latitude and longitude.
     *
     * @var list<array{float, float}>
     */
    private const array Places = [
        [25.0805, 55.1403], // Dubai Marina
        [25.2532, 55.3657], // Dubai International Airport
        [25.1972, 55.2744], // Downtown Dubai
        [25.2700, 55.3095], // Deira
        [25.2110, 55.2520], // Jumeirah
        [25.1866, 55.2636], // Business Bay
        [25.1136, 55.1960], // Al Barsha
        [25.0693, 55.1417], // Jumeirah Lakes Towers
        [25.1124, 55.1390], // Palm Jumeirah
        [25.1212, 55.3773], // Dubai Silicon Oasis
        [25.2190, 55.4190], // Mirdif
        [25.1380, 55.2300], // Al Quoz
        [25.2550, 55.2970], // Bur Dubai
        [25.1650, 55.4080], // International City
    ];

    /**
     * @param  array<string, int>  $riders  the number of generated trips for each rider, by first name
     * @param  list<string>  $drivers  the first names of the drivers
     * @return list<PlannedTrip> in the order of the request time
     */
    public function plan(array $riders, array $drivers): array
    {
        $trips = $this->namedTrips();

        foreach ($riders as $rider => $count) {
            array_push($trips, ...$this->generatedTrips($rider, $count, in_array($rider, $drivers, true)));
        }

        usort($trips, fn (PlannedTrip $a, PlannedTrip $b): int => [$a->requestedAt, $a->key] <=> [$b->requestedAt, $b->key]);

        return $this->schedule($trips, $drivers);
    }

    /**
     * A whole number from the key, always the same for the same key.
     */
    public static function number(string $key, int $min, int $max): int
    {
        return $min + crc32($key) % ($max - $min + 1);
    }

    /**
     * The trips that the lessons name. Each one has a label, or is open at the end of the demo period.
     *
     * @return list<PlannedTrip>
     */
    private function namedTrips(): array
    {
        return [
            // The drive from Dubai Marina to the airport took 53 minutes. The maps provider predicted 32 minutes.
            new PlannedTrip(
                key: 'layla-airport',
                rider: 'layla',
                pickup: $this->place(0),
                dropoff: $this->place(1),
                metres: 34_200,
                predictedSeconds: 1_920,
                actualSeconds: 3_180,
                requestedAt: CarbonImmutable::parse('2026-11-12 14:10:00'),
                label: 'fare-above-estimate',
            ),
            $this->draft('layla-longer-road', 'layla', '2026-09-18 05:40:00', label: 'partial-refund'),
            $this->draft('yusuf-wrong-dropoff', 'yusuf', '2026-10-05 09:15:00', label: 'full-refund'),
            $this->draft('noor-early-start', 'noor', '2026-10-20 16:30:00', label: 'partial-refund'),
            $this->draft('sara-unpaid', 'sara', '2026-11-20 07:50:00', payment: PaymentOutcome::ChargeFailed, label: 'unpaid'),
            $this->draft('yusuf-rest-failed', 'yusuf', '2026-11-22 18:20:00', payment: PaymentOutcome::RestFailed, slowPercent: 160, label: 'partially-paid'),
            $this->draft('dina-rest-pending', 'dina', '2026-11-30 17:40:00', payment: PaymentOutcome::RestPending, slowPercent: 150, label: 'partially-paid'),
            $this->draft('fadi-refused', 'fadi', '2026-11-25 10:05:00', TripOutcome::NoDriverAccepted, PaymentOutcome::AuthorizationFailed, label: 'authorization-failed'),
            $this->draft('rania-no-answer', 'rania', '2026-11-26 12:45:00', TripOutcome::NoDriverAccepted, PaymentOutcome::AuthorizationCancelled, label: 'authorization-cancelled'),
            $this->draft('zaid-open', 'zaid', '2026-11-30 21:28:00', TripOutcome::Requested),
            $this->draft('lina-open', 'lina', '2026-11-30 21:24:00', TripOutcome::Matched),
            $this->draft('hadi-open', 'hadi', '2026-11-30 21:18:00', TripOutcome::EnRoute),
            $this->draft('maya-open', 'maya', '2026-11-30 21:05:00', TripOutcome::InProgress),
        ];
    }

    /**
     * The generated trips of one rider, spread over the days before the rider's first unpaid trip.
     * A rider who is also a driver rides late in the evening, after the hours of the generated trips.
     *
     * @return list<PlannedTrip>
     */
    private function generatedTrips(string $rider, int $count, bool $isDriver): array
    {
        $days = $this->daysBeforeUnpaidTrip($rider);
        $trips = [];

        for ($index = 0; $index < $count; $index++) {
            $key = "{$rider}-{$index}";
            $day = intdiv($index * $days, $count) + self::number("day:{$key}", 0, max(0, intdiv($days, $count) - 1));
            $second = $isDriver
                ? 20 * 3600 + self::number("second:{$key}", 0, 1_799)
                : 3 * 3600 + self::number("second:{$key}", 0, 15 * 3600 - 1);

            $trips[] = $this->draft(
                $key,
                $rider,
                CarbonImmutable::parse(self::Start)->addDays($day)->addSeconds($second)->toDateTimeString(),
                $this->generatedOutcome($key),
                allowApproximate: true,
            );
        }

        return $trips;
    }

    /**
     * One trip in five does not complete: the rider cancels it, the driver cancels it, or no driver accepts it.
     */
    private function generatedOutcome(string $key): TripOutcome
    {
        return match (self::number("outcome:{$key}", 0, 19)) {
            0 => TripOutcome::RiderCancelledBeforeMatch,
            7 => TripOutcome::RiderCancelledAfterMatch,
            13 => TripOutcome::DriverCancelled,
            17 => TripOutcome::NoDriverAccepted,
            default => TripOutcome::Completed,
        };
    }

    /**
     * The number of days, from the start, in which the rider can request a generated trip.
     */
    private function daysBeforeUnpaidTrip(string $rider): int
    {
        $start = CarbonImmutable::parse(self::Start);
        $days = self::Days;

        foreach ($this->namedTrips() as $trip) {
            if ($trip->rider === $rider && $trip->payment !== PaymentOutcome::Normal && $trip->outcome === TripOutcome::Completed) {
                $days = min($days, (int) $start->diffInDays($trip->requestedAt->startOfDay()));
            }
        }

        return $days;
    }

    /**
     * A trip between two places, with a journey from the key.
     *
     * The road distance is 1.35 times the straight-line distance. The predicted speed is 12 to 18 metres a second.
     * The drive takes 80% to 135% of the predicted duration, or the given percentage.
     * An approximate estimate has the straight-line distance and no predicted duration.
     */
    private function draft(
        string $key,
        string $rider,
        string $requestedAt,
        TripOutcome $outcome = TripOutcome::Completed,
        PaymentOutcome $payment = PaymentOutcome::Normal,
        ?int $slowPercent = null,
        ?string $label = null,
        bool $allowApproximate = false,
    ): PlannedTrip {
        $from = self::number("from:{$key}", 0, count(self::Places) - 1);
        $to = ($from + self::number("to:{$key}", 1, count(self::Places) - 1)) % count(self::Places);
        $pickup = $this->place($from);
        $dropoff = $this->place($to);

        $straightLine = Distance::straightLineMetres($pickup, $dropoff);
        $approximate = $allowApproximate && self::number("approximate:{$key}", 0, 14) === 0;
        $metres = $approximate ? $straightLine : (int) round($straightLine * 1.35);
        $seconds = intdiv($metres, self::number("speed:{$key}", 12, 18));

        return new PlannedTrip(
            key: $key,
            rider: $rider,
            pickup: $pickup,
            dropoff: $dropoff,
            metres: $metres,
            predictedSeconds: $approximate ? null : $seconds,
            actualSeconds: intdiv($seconds * ($slowPercent ?? self::number("slow:{$key}", 80, 135)), 100),
            requestedAt: CarbonImmutable::parse($requestedAt),
            outcome: $outcome,
            payment: $payment,
            label: $label,
        );
    }

    /**
     * Gives each trip its driver and its times, in the order of the request time.
     *
     * A trip that starts while its rider is in a trip moves to ten minutes after that trip.
     * A trip with no free driver becomes a trip that no driver accepted.
     *
     * @param  list<PlannedTrip>  $trips
     * @param  list<string>  $drivers
     * @return list<PlannedTrip>
     */
    private function schedule(array $trips, array $drivers): array
    {
        /** @var array<string, CarbonImmutable> $freeAt the time each user is free again, as a rider or as a driver */
        $freeAt = [];

        foreach ($trips as $trip) {
            $riderFreeAt = $freeAt[$trip->rider] ?? null;

            if ($riderFreeAt && $trip->requestedAt->lt($riderFreeAt->addMinutes(10))) {
                $trip->requestedAt = $riderFreeAt->addMinutes(10);
            }

            if ($trip->outcome->hasDriver()) {
                $trip->driver = $this->freeDriver($trip, $drivers, $freeAt);
                $trip->outcome = $trip->driver ? $trip->outcome : TripOutcome::NoDriverAccepted;
            }

            $this->setTimes($trip);

            // An open trip keeps its rider and its driver until after the end of the demo period.
            $busyUntil = $trip->outcome->isOpen() ? CarbonImmutable::parse(self::End)->addDay() : $trip->endedAt();

            foreach (array_filter([$trip->rider, $trip->driver]) as $user) {
                $freeAt[$user] = isset($freeAt[$user]) ? $busyUntil->max($freeAt[$user]) : $busyUntil;
            }
        }

        usort($trips, fn (PlannedTrip $a, PlannedTrip $b): int => [$a->requestedAt, $a->key] <=> [$b->requestedAt, $b->key]);

        return $trips;
    }

    /**
     * The first driver, from a start that the key gives, who is free and is not the rider.
     *
     * @param  list<string>  $drivers
     * @param  array<string, CarbonImmutable>  $freeAt
     */
    private function freeDriver(PlannedTrip $trip, array $drivers, array $freeAt): ?string
    {
        $start = self::number("driver:{$trip->key}", 0, count($drivers) - 1);

        for ($offset = 0; $offset < count($drivers); $offset++) {
            $driver = $drivers[($start + $offset) % count($drivers)];
            $driverFreeAt = $freeAt[$driver] ?? null;

            if ($driver !== $trip->rider && (! $driverFreeAt || $driverFreeAt->lt($trip->requestedAt))) {
                return $driver;
            }
        }

        return null;
    }

    /**
     * The times of each move of the trip, from its request time and its outcome.
     */
    private function setTimes(PlannedTrip $trip): void
    {
        $key = $trip->key;

        if ($trip->outcome === TripOutcome::NoDriverAccepted) {
            $trip->cancelledAt = $trip->requestedAt->addSeconds(self::SearchSeconds);
        }

        if ($trip->outcome === TripOutcome::RiderCancelledBeforeMatch) {
            $trip->cancelledAt = $trip->requestedAt->addSeconds(self::number("cancel:{$key}", 60, 240));
        }

        if (! $trip->outcome->hasDriver()) {
            return;
        }

        $trip->matchedAt = $trip->requestedAt->addSeconds(self::number("match:{$key}", 20, 120));

        if (in_array($trip->outcome, [TripOutcome::RiderCancelledAfterMatch, TripOutcome::DriverCancelled], true)) {
            $trip->cancelledAt = $trip->matchedAt->addSeconds(self::number("cancel:{$key}", 60, 200));
        }

        if (in_array($trip->outcome, [TripOutcome::EnRoute, TripOutcome::InProgress, TripOutcome::Completed], true)) {
            $trip->departedAt = $trip->matchedAt->addSeconds(self::number("depart:{$key}", 30, 90));
        }

        if (in_array($trip->outcome, [TripOutcome::InProgress, TripOutcome::Completed], true)) {
            $trip->pickedUpAt = $trip->departedAt->addSeconds(self::number("pickup:{$key}", 180, 600));
        }

        if ($trip->outcome === TripOutcome::Completed) {
            $trip->completedAt = $trip->pickedUpAt->addSeconds($trip->actualSeconds);
        }
    }

    private function place(int $index): Point
    {
        return Point::fromArray(['latitude' => self::Places[$index][0], 'longitude' => self::Places[$index][1]]);
    }
}
