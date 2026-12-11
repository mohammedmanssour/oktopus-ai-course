<?php

namespace Database\Seeders\Demo;

use Carbon\CarbonImmutable;
use Modules\Shared\Support\Point;

/**
 * One trip of the demo data before it is written. TripPlanner fills the driver and the times.
 */
final class PlannedTrip
{
    public ?string $driver = null;

    public ?CarbonImmutable $matchedAt = null;

    public ?CarbonImmutable $departedAt = null;

    public ?CarbonImmutable $pickedUpAt = null;

    public ?CarbonImmutable $completedAt = null;

    public ?CarbonImmutable $cancelledAt = null;

    /**
     * @param  string  $key  a stable name for the trip; every number of the trip comes from it
     * @param  string  $rider  the first name of the rider
     * @param  ?int  $predictedSeconds  null for an approximate estimate
     * @param  int  $actualSeconds  the seconds from the pickup to the completion
     * @param  ?string  $label  the name of a case that the lessons use
     */
    public function __construct(
        public readonly string $key,
        public readonly string $rider,
        public readonly Point $pickup,
        public readonly Point $dropoff,
        public readonly int $metres,
        public readonly ?int $predictedSeconds,
        public readonly int $actualSeconds,
        public CarbonImmutable $requestedAt,
        public TripOutcome $outcome = TripOutcome::Completed,
        public readonly PaymentOutcome $payment = PaymentOutcome::Normal,
        public readonly ?string $label = null,
    ) {}

    public function isApproximate(): bool
    {
        return $this->predictedSeconds === null;
    }

    /**
     * The time of the last change of the trip.
     */
    public function endedAt(): CarbonImmutable
    {
        return $this->completedAt ?? $this->cancelledAt ?? $this->pickedUpAt ?? $this->departedAt ?? $this->matchedAt ?? $this->requestedAt;
    }
}
