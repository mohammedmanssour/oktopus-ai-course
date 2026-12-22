<?php

namespace Modules\Support\Enums;

use Modules\Users\Enums\Channel;

/**
 * The readers of a help article. Each help article has one audience (ADR 0030).
 *
 * An article for riders and drivers has the audience AllUsers. An admin policy has the audience Admin, and no
 * app of a rider or a driver can read it.
 */
enum HelpArticleAudience: string
{
    case Rider = 'rider';
    case Driver = 'driver';
    case AllUsers = 'all_users';
    case Admin = 'admin';

    /**
     * The audiences whose help articles a request of this channel can read. The channel comes from the credential
     * of the request (ADR 0001), so a user cannot select a different audience. A new channel does not pass PHPStan
     * until it has its audiences here.
     *
     * @return list<self>
     */
    public static function readableIn(Channel $channel): array
    {
        return match ($channel) {
            Channel::UserApp => [self::Rider, self::AllUsers],
            Channel::DriverApp => [self::Driver, self::AllUsers],
            Channel::AdminPanel => self::cases(),
        };
    }
}
