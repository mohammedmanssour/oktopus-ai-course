<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Data\FoundHelpArticleData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Data\HelpArticleSearchResultData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * The vectors are fixed directions (FakeVectors). The question "how do i pay it?" has the direction [1, 0]. The
 * similarity of an article is then the cosine of its direction and [1, 0]: [1, 0.2] is 0.981, [1, 1] is 0.707, and
 * [0, 1] is 0. Each article of a test has one chunk with that direction, when the test does not add more. The tests
 * prove the list of articles: the best chunk of each article, the limit, and the sequence. SearchHelpArticleChunksTest
 * proves the query. No test proves that the embedding model is good.
 */
class SearchHelpArticlesTest extends TestCase
{
    use RefreshDatabase;

    private const string QUESTION = 'how do i pay it?';

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.search.min_similarity' => 0.5]);
        FakeVectors::fake([self::QUESTION => [1, 0]]);
    }

    #[Test]
    public function the_nearest_article_is_first_and_each_result_has_its_similarity(): void
    {
        $this->article('payment-methods', HelpArticleAudience::Rider, [1, 1]);
        $this->article('pay-an-unpaid-trip', HelpArticleAudience::Rider, [1, 0.2]);

        $result = $this->search();

        $this->assertSame(['pay-an-unpaid-trip', 'payment-methods'], $this->slugs($result));
        $this->assertEqualsWithDelta(0.981, $result->articles[0]->similarity, 0.001);
        $this->assertEqualsWithDelta(0.707, $result->articles[1]->similarity, 0.001);
    }

    #[Test]
    public function an_article_below_the_minimum_similarity_is_not_in_the_result(): void
    {
        $this->article('pay-an-unpaid-trip', HelpArticleAudience::Rider, [1, 0.2]);
        $this->article('request-a-trip', HelpArticleAudience::Rider, [1, 2]);

        $this->assertSame(['pay-an-unpaid-trip'], $this->slugs($this->search()));
        $this->assertSame(['pay-an-unpaid-trip', 'request-a-trip'], $this->slugs($this->search(minSimilarity: 0.0)));
    }

    #[Test]
    public function no_article_near_enough_is_an_empty_result_and_not_an_error(): void
    {
        $this->article('request-a-trip', HelpArticleAudience::Rider, [0, 1]);

        $result = $this->search();

        $this->assertSame([], $result->articles);
        $this->assertSame(0.5, $result->min_similarity);
    }

    #[Test]
    public function the_limit_of_the_search_is_the_given_limit_or_the_default_and_never_above_the_maximum(): void
    {
        foreach (range(1, 12) as $index) {
            $this->article("article-{$index}", HelpArticleAudience::Rider, [1, $index / 100]);
        }

        $this->assertSame(['article-1', 'article-2'], $this->slugs($this->search(limit: 2)));
        $this->assertSame(5, $this->search()->limit);
        $this->assertCount(5, $this->search()->articles);
        $this->assertSame(10, $this->search(limit: 50)->limit);
        $this->assertCount(10, $this->search(limit: 50)->articles);
    }

    #[Test]
    public function an_article_is_in_the_result_one_time_with_the_similarity_of_its_best_chunk(): void
    {
        $long = $this->article('refund-policy', HelpArticleAudience::Rider, [1, 1]);
        $this->chunk($long, 1, [1, 0.1]);
        $this->chunk($long, 2, [1, 0.3]);
        $this->article('ask-for-a-refund', HelpArticleAudience::Rider, [1, 0.2]);

        $result = $this->search();

        $this->assertSame(['refund-policy', 'ask-for-a-refund'], $this->slugs($result));
        $this->assertEqualsWithDelta(0.995, $result->articles[0]->similarity, 0.001);
    }

    #[Test]
    public function an_article_with_many_near_chunks_does_not_fill_the_result_alone(): void
    {
        config(['support.articles.search.chunks_for_one_article' => 4]);
        $long = $this->article('refund-policy', HelpArticleAudience::Rider, [1, 0]);

        foreach (range(1, 5) as $position) {
            $this->chunk($long, $position, [1, $position / 100]);
        }

        $this->article('ask-for-a-refund', HelpArticleAudience::Rider, [1, 0.5]);
        $this->article('after-a-refund', HelpArticleAudience::Rider, [1, 0.6]);

        $this->assertSame(['refund-policy', 'ask-for-a-refund', 'after-a-refund'], $this->slugs($this->search(limit: 3)));
        $this->assertSame(['refund-policy'], $this->slugs($this->search(limit: 1)));
    }

    #[Test]
    public function an_article_without_a_searchable_chunk_is_not_in_the_result(): void
    {
        $this->article('current', HelpArticleAudience::Rider, [1, 0]);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'no-chunk']);
        $this->article('other-model', HelpArticleAudience::Rider, [1, 0])->chunks()->update(['embedding_model' => 'voyage-3.5']);

        $this->assertSame(['current'], $this->slugs($this->search()));
    }

    /**
     * The admin policy is the nearest article in each case. The user app and the driver app must not get it.
     *
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('channels')]
    public function each_channel_gets_only_its_audiences_also_when_an_admin_policy_is_the_nearest_article(Channel $channel, array $expected): void
    {
        $this->article('refund-policy', HelpArticleAudience::Admin, [1, 0]);
        $this->article('ask-for-a-refund', HelpArticleAudience::Rider, [1, 0.1]);
        $this->article('cancel-an-accepted-trip', HelpArticleAudience::Driver, [1, 0.2]);
        $this->article('send-a-support-request', HelpArticleAudience::AllUsers, [1, 0.3]);

        $this->assertSame($expected, $this->slugs($this->search(channel: $channel)));
    }

    /**
     * @return array<string, array{Channel, list<string>}>
     */
    public static function channels(): array
    {
        return [
            'the user app' => [Channel::UserApp, ['ask-for-a-refund', 'send-a-support-request']],
            'the driver app' => [Channel::DriverApp, ['cancel-an-accepted-trip', 'send-a-support-request']],
            'the admin panel' => [Channel::AdminPanel, ['refund-policy', 'ask-for-a-refund', 'cancel-an-accepted-trip', 'send-a-support-request']],
        ];
    }

    #[Test]
    public function the_question_is_normalized_and_embedded_one_time_as_a_query(): void
    {
        $this->article('pay-an-unpaid-trip', HelpArticleAudience::Rider, [1, 0]);

        $result = $this->search('  How do I   PAY it?');

        $this->assertSame(self::QUESTION, $result->question);
        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs === [self::QUESTION]
            && $prompt->providerOptions['input_type'] === 'query');
    }

    #[Test]
    public function a_repeated_question_in_a_different_form_reads_the_vector_from_the_cache(): void
    {
        $requests = 0;
        Embeddings::fake(function (EmbeddingsPrompt $prompt) use (&$requests): array {
            $requests++;

            return [FakeVectors::vector([1, 0])];
        });
        $this->article('pay-an-unpaid-trip', HelpArticleAudience::Rider, [1, 0]);

        $this->search('How do I pay it?');
        $second = $this->search('how do i  pay it?');

        $this->assertSame(1, $requests);
        $this->assertSame(['pay-an-unpaid-trip'], $this->slugs($second));
    }

    #[Test]
    public function a_result_has_no_vector(): void
    {
        $this->article('pay-an-unpaid-trip', HelpArticleAudience::Rider, [1, 0]);

        $article = $this->search()->articles[0]->article;

        $this->assertArrayNotHasKey('embedding', $article->getAttributes());
        $this->assertSame('pay-an-unpaid-trip', $article->slug);
    }

    #[Test]
    #[DataProvider('providerErrors')]
    public function an_error_of_the_ai_provider_becomes_the_exception_of_the_search(Throwable $error): void
    {
        EmbedTexts::mock()->shouldReceive('handle')->andThrow($error);

        try {
            $this->search();
            $this->fail('The search did not fail.');
        } catch (HelpArticleSearchUnavailableException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertSame('The search of help articles is unavailable. Try again later.', $exception->getMessage());
            $this->assertSame($error, $exception->getPrevious());
        }
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function providerErrors(): array
    {
        return [
            'a provider that fails' => [new AiProviderUnavailableException(new Exception('Rate limit exceeded.'))],
            'a provider that is too slow' => [new AiProviderTimeoutException(new Exception('cURL error 28'))],
        ];
    }

    /**
     * An article with one chunk at position 0.
     *
     * @param  list<float|int>  $direction
     */
    private function article(string $slug, HelpArticleAudience $audience, array $direction): HelpArticle
    {
        return HelpArticle::factory()->forAudience($audience)->withChunk(FakeVectors::vector($direction))->create(['slug' => $slug]);
    }

    /**
     * @param  list<float|int>  $direction
     */
    private function chunk(HelpArticle $article, int $position, array $direction): void
    {
        HelpArticleChunk::factory()->for($article, 'article')->at($position)->withVector(FakeVectors::vector($direction))->create();
    }

    private function search(string $question = self::QUESTION, Channel $channel = Channel::UserApp, ?int $limit = null, ?float $minSimilarity = null): HelpArticleSearchResultData
    {
        return SearchHelpArticles::make()->handle($channel, HelpArticleSearchData::fromArray([
            'question' => $question,
            'limit' => $limit,
            'min_similarity' => $minSimilarity,
        ]));
    }

    /**
     * @return list<string>
     */
    private function slugs(HelpArticleSearchResultData $result): array
    {
        return array_map(fn (FoundHelpArticleData $found): string => $found->article->slug, $result->articles);
    }
}
