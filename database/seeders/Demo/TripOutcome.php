<?php

namespace Database\Seeders\Demo;

/**
 * How a planned trip of the demo data ends, or where it stands at the end of the demo period.
 */
enum TripOutcome
{
    case Completed;
    case RiderCancelledBeforeMatch;
    case RiderCancelledAfterMatch;
    case DriverCancelled;
    case NoDriverAccepted;
    case Requested;
    case Matched;
    case EnRoute;
    case InProgress;

    /**
     * A driver accepted the trip.
     */
    public function hasDriver(): bool
    {
        return ! in_array($this, [self::RiderCancelledBeforeMatch, self::NoDriverAccepted, self::Requested], true);
    }

    /**
     * The trip is still open at the end of the demo period.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Requested, self::Matched, self::EnRoute, self::InProgress], true);
    }
}
