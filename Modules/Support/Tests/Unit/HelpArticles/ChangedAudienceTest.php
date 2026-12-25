<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Data\FoundHelpArticleData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Support\Tools\FindHelpArticles;
use Modules\Support\Tools\LookupTrip;
use Modules\Trips\Enums\TripCancellationReason;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An article became an admin policy, and its ingestion did not run: its chunks still have the old audience (ADR 0047).
 * The article is the nearest one to the question. No way to read chunks for a rider or a driver gives its text: the
 * block of the prompt, the search tool, the search page, and the search by code of the trip tool.
 */
class ChangedAudienceTest extends TestCase
{
    use RefreshDatabase;

    private const string QUESTION = 'How do I ask for a refund?';

    private const string SECRET = 'An internal limit of 200 AED.';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'support.articles.context.limit' => 5,
            'support.articles.search.min_similarity' => 0.5,
        ]);
        FakeVectors::fake([
            SearchHelpArticles::normalize(self::QUESTION) => [1, 0],
            SearchHelpArticles::normalize(LookupTrip::ruleQuery(TripCancellationReason::DriverCancelled)) => [1, 0],
        ]);
    }

    /**
     * @return array<string, array{Channel, HelpArticleAudience}>
     */
    public static function apps(): array
    {
        return [
            'a rider' => [Channel::UserApp, HelpArticleAudience::Rider],
            'a driver' => [Channel::DriverApp, HelpArticleAudience::Driver],
        ];
    }

    #[Test]
    #[DataProvider('apps')]
    public function the_block_of_the_prompt_does_not_have_it(Channel $channel, HelpArticleAudience $before): void
    {
        $this->articleThatBecameAnAdminPolicy($before);

        $block = (string) HelpArticlesBlock::for(RetrieveHelpArticles::make()->handle($channel, self::QUESTION));

        $this->assertSame(['send-a-support-request'], HelpArticlesBlock::slugs($block));
        $this->assertStringNotContainsString(self::SECRET, $block);
    }

    #[Test]
    #[DataProvider('apps')]
    public function the_search_tool_does_not_find_it(Channel $channel, HelpArticleAudience $before): void
    {
        $this->articleThatBecameAnAdminPolicy($before);

        $result = (string) (new FindHelpArticles($channel, TurnChunks::none()))->handle(new Request(['query' => self::QUESTION]));

        $this->assertSame(['send-a-support-request'], HelpArticlesBlock::slugs($result));
        $this->assertStringNotContainsString(self::SECRET, $result);
    }

    #[Test]
    #[DataProvider('apps')]
    public function the_search_page_does_not_find_it(Channel $channel, HelpArticleAudience $before): void
    {
        $this->articleThatBecameAnAdminPolicy($before);

        $result = SearchHelpArticles::make()->handle($channel, HelpArticleSearchData::fromArray(['question' => self::QUESTION]));

        $this->assertSame(['send-a-support-request'], array_map(fn (FoundHelpArticleData $found): string => $found->article->slug, $result->articles));
    }

    #[Test]
    public function the_trip_tool_does_not_add_it_to_a_cancelled_trip(): void
    {
        $this->articleThatBecameAnAdminPolicy(HelpArticleAudience::Rider);
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->cancelled()->create(['cancellation_reason' => TripCancellationReason::DriverCancelled]);

        $result = (new LookupTrip($user, TurnChunks::none()))->handle(new Request(['trip_id' => $trip->id]));

        $this->assertStringContainsString('<help_article slug="send-a-support-request"', $result);
        $this->assertStringNotContainsString(self::SECRET, $result);
    }

    private function articleThatBecameAnAdminPolicy(HelpArticleAudience $before): void
    {
        HelpArticle::factory()->forAudience($before)->withChunk(FakeVectors::vector([1, 0]))->create(['slug' => 'ask-for-a-refund', 'body' => self::SECRET])
            ->update(['audience' => HelpArticleAudience::Admin]);
        HelpArticle::factory()->forAudience(HelpArticleAudience::AllUsers)->withChunk(FakeVectors::vector([1, 0.3]))->create(['slug' => 'send-a-support-request']);
    }
}
