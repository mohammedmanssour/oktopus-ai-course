<?php

namespace Database\Seeders\Demo;

/**
 * What the payment provider answered for the payments of a planned trip.
 */
enum PaymentOutcome
{
    /** Each payment got the answer that the trip needs: authorized, released or succeeded. */
    case Normal;

    /** The provider refused each payment of a completed trip: an unpaid trip with a paid amount of zero. */
    case ChargeFailed;

    /** The authorized payment succeeded, and the provider refused the rest: a partially paid trip. */
    case RestFailed;

    /** The authorized payment succeeded, and the rest has no answer yet: a partially paid trip. */
    case RestPending;

    /** The provider refused the authorization at a match, so the match failed. */
    case AuthorizationFailed;

    /** The provider gave no answer at a match, so the app cancelled the payment and the match failed. */
    case AuthorizationCancelled;
}
