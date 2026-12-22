<?php

namespace Modules\Support\Tests\Unit\Enums;

use Modules\Support\Enums\HelpArticleAudience;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HelpArticleAudienceTest extends TestCase
{
    #[Test]
    public function the_user_app_reads_the_articles_for_riders_and_for_all_users(): void
    {
        $this->assertSame([HelpArticleAudience::Rider, HelpArticleAudience::AllUsers], HelpArticleAudience::readableIn(Channel::UserApp));
    }

    #[Test]
    public function the_driver_app_reads_the_articles_for_drivers_and_for_all_users(): void
    {
        $this->assertSame([HelpArticleAudience::Driver, HelpArticleAudience::AllUsers], HelpArticleAudience::readableIn(Channel::DriverApp));
    }

    #[Test]
    public function the_admin_panel_reads_each_article(): void
    {
        $this->assertSame(HelpArticleAudience::cases(), HelpArticleAudience::readableIn(Channel::AdminPanel));
    }

    #[Test]
    public function only_the_admin_panel_reads_an_admin_policy(): void
    {
        foreach (Channel::cases() as $channel) {
            $this->assertSame(
                $channel === Channel::AdminPanel,
                in_array(HelpArticleAudience::Admin, HelpArticleAudience::readableIn($channel), true),
                "The channel {$channel->value} has the wrong access to an admin policy.",
            );
        }
    }
}
