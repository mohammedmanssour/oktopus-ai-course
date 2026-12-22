<?php

namespace Modules\Support\Tests\Unit\Models;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HelpArticleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{Channel, list<string>}>
     */
    public static function channels(): array
    {
        return [
            'the user app' => [Channel::UserApp, ['for-riders', 'for-all-users']],
            'the driver app' => [Channel::DriverApp, ['for-drivers', 'for-all-users']],
            'the admin panel' => [Channel::AdminPanel, ['for-riders', 'for-drivers', 'for-all-users', 'for-admins']],
        ];
    }

    /**
     * @param  list<string>  $slugs
     */
    #[Test]
    #[DataProvider('channels')]
    public function a_channel_reads_only_the_articles_of_its_audiences(Channel $channel, array $slugs): void
    {
        $this->oneArticleForEachAudience();

        $read = HelpArticle::query()->readableIn($channel)->orderBy('id')->pluck('slug')->all();

        $this->assertSame($slugs, $read);
    }

    #[Test]
    public function no_app_of_a_rider_or_a_driver_reads_an_admin_policy(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->count(3)->create();

        $this->assertSame(0, HelpArticle::query()->readableIn(Channel::UserApp)->count());
        $this->assertSame(0, HelpArticle::query()->readableIn(Channel::DriverApp)->count());
    }

    #[Test]
    public function two_articles_cannot_have_one_slug(): void
    {
        HelpArticle::factory()->create(['slug' => 'pay-an-unpaid-trip']);

        $this->expectException(UniqueConstraintViolationException::class);

        HelpArticle::factory()->create(['slug' => 'pay-an-unpaid-trip']);
    }

    private function oneArticleForEachAudience(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'for-riders']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Driver)->create(['slug' => 'for-drivers']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::AllUsers)->create(['slug' => 'for-all-users']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(['slug' => 'for-admins']);
    }
}
