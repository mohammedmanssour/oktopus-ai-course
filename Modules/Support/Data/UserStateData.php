<?php

namespace Modules\Support\Data;

use Modules\Shared\Support\Money;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Role;

/**
 * The state of a user at the moment of a question, as Oktopus records it: the roles, the open trip, and the unpaid
 * trip. ReadUserState reads it before each turn, and RequestContext writes it in the user data block of the prompt.
 *
 * It has no name, no phone number, no email address, and no payment method. A new fact here is paid in each turn
 * of each user, so it needs a reason and a measurement (ADR 0029).
 */
final readonly class UserStateData
{
    /**
     * @param  list<Role>  $roles  the roles of the user that have an app with a chat: rider and driver
     * @param  ?Trip  $openTrip  the open trip of the user in the role of the app; null for none
     * @param  ?Trip  $unpaidTrip  the unpaid trip of the user as a rider, in the user app only; null for none
     * @param  ?Money  $toPay  what the unpaid trip still owes; null when there is no unpaid trip
     */
    public function __construct(
        public array $roles,
        public ?Trip $openTrip = null,
        public ?Trip $unpaidTrip = null,
        public ?Money $toPay = null,
    ) {}
}
