<?php

namespace Modules\Support\Actions;

use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\UserStateData;
use Modules\Trips\Enums\TripStatus;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;

/**
 * The state of the user before a turn, for the user data block of the prompt (ADR 0029). Oktopus knows it before
 * the model reads the question, so the model gets it, and it does not need a tool call to find it.
 *
 * The action runs before each turn, also in a stored conversation: a conversation lasts days, and the state of its
 * first turn is old at its next turn. It reads three facts, with the relations and the scopes of Oktopus:
 *
 * - The roles of the user that have an app with a chat: rider and driver. A user who rides and drives asks in one
 *   app about the other role, and the block lets the model name the other app. The role admin is not in the block:
 *   it gives no right in a chat, and the tool set of the app is the permission (ADR 0020).
 * - The open trip in the role of the app: a trip that the user requested in the user app, a trip that the user
 *   drives in the driver app. A user has one open trip at most in each role.
 * - The unpaid trip, in the user app only: it stops a rider who requests a trip, and only the user app pays it.
 *   A rider with an unpaid trip cannot request a new trip, so a rider has one unpaid trip at most. The action reads
 *   the oldest, with what it still owes.
 *
 * Four queries at most: the roles, the open trip, the unpaid trip, and its payments.
 */
class ReadUserState
{
    use AsFake,
        AsObject;

    /**
     * @throws LogicException for the admin panel: it has no chat
     */
    public function handle(User $user, Channel $channel): UserStateData
    {
        $roles = array_values(array_filter(
            [Role::Rider, Role::Driver],
            fn (Role $role): bool => $user->roles->contains('name', $role->value),
        ));

        $openTrip = match ($channel) {
            Channel::UserApp => $user->trips()->open()->first(),
            Channel::DriverApp => $user->drivenTrips()->open()->first(),
            Channel::AdminPanel => throw new LogicException('The admin panel has no chat: an admin reads a user in the admin panel.'),
        };

        $unpaidTrip = $channel === Channel::UserApp ? self::unpaidTripOf($user) : null;

        return new UserStateData(
            $roles,
            $openTrip,
            $unpaidTrip,
            $unpaidTrip?->final_fare?->subtract($unpaidTrip->getPaidAmount()),
        );
    }

    /**
     * The oldest completed trip of the rider that the succeeded payments do not cover, with its payments; null for none.
     */
    public static function unpaidTripOf(User $user): ?Trip
    {
        return $user->trips()
            ->status(TripStatus::Completed)
            ->whereNotFullyPaid()
            ->with('payments')
            ->oldest('id')
            ->first();
    }
}
