<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Prompts\RerankingPrompt;
use Laravel\Ai\Reranking;
use Laravel\Ai\Responses\Data\RankedDocument;
use Mockery;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Enums\SearchQuestionOrigin;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use Throwable;

/**
 * The vectors are fixed directions (FakeVectors), as in SearchHelpArticleChunksTest. The question has the direction
 * [1, 0], so a chunk with [1, 0.1] is nearer than a chunk with [1, 0.5]. Each article of a test has one chunk, when
 * the test does not add more. The tests prove the retrieval step: the limit in chunks, the maximum of the block, the
 * channel, and the states with no chunk. SearchHelpArticleChunksTest proves the query.
 */
class RetrieveHelpArticlesTest extends TestCase
{
    use RefreshDatabase;

    private const string QUESTION = 'How do I pay it?';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'support.articles.context.limit' => 5,
            'support.articles.context.max_tokens' => 2500,
            'support.articles.search.min_similarity' => 0.5,
        ]);
        FakeVectors::fake(['how do i pay it?' => [1, 0]]);
    }

    #[Test]
    public function it_returns_the_nearest_chunks_of_the_channel_up_to_the_limit_of_the_context(): void
    {
        config(['support.articles.context.limit' => 3]);
        $this->article('payment-methods', [1, 0.3]);
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        $this->article('a-refused-payment', [1, 0.2]);
        $this->article('estimate-and-final-fare', [1, 0.4]);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);

        $this->assertSame(RetrievalStatus::Completed, $retrieved->status);
        $this->assertSame(['pay-an-unpaid-trip', 'a-refused-payment', 'payment-methods'], $retrieved->slugs());
        $this->assertSame(0.995, $retrieved->firstSimilarity());
        $this->assertSame(0, $retrieved->not_fit);
    }

    #[Test]
    public function the_limit_counts_chunks_and_two_chunks_of_one_article_give_one_slug(): void
    {
        config(['support.articles.context.limit' => 3]);
        $long = $this->article('refund-policy', [1, 0.1]);
        HelpArticleChunk::factory()->for($long, 'article')->at(1, 'A second part.')->withVector(FakeVectors::vector([1, 0.3]))->create();
        HelpArticleChunk::factory()->for($long, 'article')->at(2, 'A far part.')->withVector(FakeVectors::vector([1, 0.5]))->create();
        $this->article('ask-for-a-refund', [1, 0.2]);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);

        $this->assertSame([[$long->id, 0], [$long->id + 1, 0], [$long->id, 1]], array_map(fn (FoundHelpArticleChunkData $found): array => [$found->chunk->help_article_id, $found->chunk->position], $retrieved->chunks));
        $this->assertSame(['refund-policy', 'ask-for-a-refund'], $retrieved->slugs());
        $this->assertSame(RetrieveHelpArticles::estimatedTokens($retrieved->chunks), $retrieved->estimated_tokens);
    }

    #[Test]
    public function the_limit_of_the_context_is_not_the_limit_of_a_search_page(): void
    {
        config(['support.articles.context.limit' => 1, 'support.articles.search.default_limit' => 5]);
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        $this->article('a-refused-payment', [1, 0.2]);

        $this->assertSame(['pay-an-unpaid-trip'], RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION)->slugs());
    }

    #[Test]
    public function a_chunk_that_does_not_fit_the_maximum_is_left_out_whole_and_counted(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1], ['body' => str_repeat('Pay the trip. ', 20)]);
        $this->article('refund-policy-for-riders', [1, 0.2], ['body' => str_repeat('A long rule. ', 400)]);
        $this->article('payment-methods', [1, 0.3], ['body' => str_repeat('Add a card. ', 20)]);
        config(['support.articles.context.max_tokens' => 400]);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);

        $this->assertSame(['pay-an-unpaid-trip', 'payment-methods'], $retrieved->slugs());
        $this->assertSame(1, $retrieved->not_fit);
        $this->assertSame(RetrieveHelpArticles::estimatedTokens($retrieved->chunks), $retrieved->estimated_tokens);
        $this->assertLessThanOrEqual(400, $retrieved->estimated_tokens);
    }

    #[Test]
    public function when_the_nearest_chunk_is_above_the_maximum_the_block_has_the_next_chunks(): void
    {
        $this->article('refund-policy-for-riders', [1, 0.1], ['body' => str_repeat('A long rule. ', 400)]);
        $this->article('pay-an-unpaid-trip', [1, 0.2]);
        config(['support.articles.context.max_tokens' => 500]);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);

        $this->assertSame(['pay-an-unpaid-trip'], $retrieved->slugs());
        $this->assertSame(1, $retrieved->not_fit);
    }

    #[Test]
    public function two_chunks_of_one_article_share_the_tags_of_the_article_in_the_estimate(): void
    {
        $long = $this->article('refund-policy', [1, 0.1]);
        HelpArticleChunk::factory()->for($long, 'article')->at(1)->withVector(FakeVectors::vector([1, 0.2]))->create();
        $this->article('ask-for-a-refund', [1, 0.3]);

        $chunks = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION)->chunks;

        $this->assertLessThan(
            RetrieveHelpArticles::estimatedTokens([$chunks[0]]) + RetrieveHelpArticles::estimatedTokens([$chunks[1]]),
            RetrieveHelpArticles::estimatedTokens([$chunks[0], $chunks[1]]),
        );
    }

    #[Test]
    public function a_chunk_of_an_admin_policy_is_never_retrieved_for_a_rider_also_when_it_is_the_nearest_chunk(): void
    {
        $this->article('unpaid-trip-policy', [1, 0], audience: HelpArticleAudience::Admin);
        $this->article('pay-an-unpaid-trip', [1, 0.2]);
        $this->article('go-online-and-offline', [1, 0.3], audience: HelpArticleAudience::Driver);

        $this->assertSame(['pay-an-unpaid-trip'], RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION)->slugs());
        $this->assertSame(['go-online-and-offline'], RetrieveHelpArticles::make()->handle(Channel::DriverApp, self::QUESTION)->slugs());
        $this->assertSame('unpaid-trip-policy', RetrieveHelpArticles::make()->handle(Channel::AdminPanel, self::QUESTION)->slugs()[0]);
    }

    #[Test]
    public function no_chunk_near_enough_is_a_completed_retrieval_with_no_chunk(): void
    {
        $this->article('request-a-trip', [0, 1]);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);

        $this->assertSame(RetrievalStatus::Completed, $retrieved->status);
        $this->assertSame([], $retrieved->chunks);
        $this->assertNull($retrieved->firstSimilarity());
    }

    #[Test]
    #[DataProvider('providerErrors')]
    public function when_the_provider_fails_the_chunks_of_the_keyword_search_have_the_status_keywords_only(Throwable $error): void
    {
        $this->article('pay-an-unpaid-trip', [0, 1], ['body' => 'Tap Pay to settle the trip.']);
        $this->article('apply-to-drive', [1, 0], ['body' => 'Your licence is a photo.']);
        EmbedTexts::mock()->shouldReceive('handle')->andThrow($error);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);

        $this->assertSame(RetrievalStatus::KeywordsOnly, $retrieved->status);
        $this->assertSame(['pay-an-unpaid-trip'], $retrieved->slugs());
        $this->assertNull($retrieved->firstSimilarity());
        $this->assertSame(RetrieveHelpArticles::estimatedTokens($retrieved->chunks), $retrieved->estimated_tokens);
    }

    #[Test]
    #[DataProvider('providerErrors')]
    public function a_failed_search_returns_no_chunk_and_writes_a_warning(Throwable $error): void
    {
        $this->article('apply-to-drive', [1, 0.1], ['body' => 'Your licence is a photo.']);
        EmbedTexts::mock()->shouldReceive('handle')->andThrow($error);
        Log::shouldReceive('warning')->once()->with('The retrieval of help articles failed. The question continues with no articles.', [
            'channel' => 'user-app',
            'exception' => $error::class,
        ]);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);

        $this->assertSame(RetrievalStatus::Unavailable, $retrieved->status);
        $this->assertSame([], $retrieved->chunks);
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

    #[Test]
    #[DataProvider('shortTexts')]
    public function a_text_below_the_minimum_length_of_a_search_makes_no_request(string $text): void
    {
        Embeddings::fake()->preventStrayEmbeddings();
        $this->article('pay-an-unpaid-trip', [1, 0.1]);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, $text);

        $this->assertSame(RetrievalStatus::Completed, $retrieved->status);
        $this->assertSame([], $retrieved->chunks);
        Embeddings::assertNothingGenerated();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function shortTexts(): array
    {
        return ['two letters' => ['ok'], 'spaces' => ["  \n "], 'an empty text' => [''], 'spaces that cannot be seen' => ["\u{200B}\u{200B}\u{200B}"]];
    }

    #[Test]
    public function with_a_limit_of_zero_the_retrieval_is_off_and_makes_no_request(): void
    {
        config(['support.articles.context.limit' => 0]);
        Embeddings::fake()->preventStrayEmbeddings();
        $this->article('pay-an-unpaid-trip', [1, 0.1]);

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);

        $this->assertSame(RetrievalStatus::Off, $retrieved->status);
        $this->assertSame([], $retrieved->chunks);
        Embeddings::assertNothingGenerated();
    }

    /**
     * The search tool calls the same action with its own limit, so the mode stops the block and not the tool.
     */
    #[Test]
    public function with_the_mode_tool_a_message_makes_no_request_and_a_search_of_the_model_works(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        config(['support.articles.mode' => 'tool']);

        $block = RetrieveHelpArticles::make()->forQuestion(Channel::UserApp, SearchQuestionData::own(self::QUESTION));
        Embeddings::assertNothingGenerated();
        $search = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION, 4);

        $this->assertSame([RetrievalStatus::Off, []], [$block->status, $block->chunks]);
        $this->assertSame([RetrievalStatus::Completed, ['pay-an-unpaid-trip']], [$search->status, $search->slugs()]);
    }

    /**
     * @param  int  $limit  the limit of the block
     */
    #[Test]
    #[TestWith(['block_and_tool', 5, 3500])]
    #[TestWith(['block_and_tool', 0, 0])]
    #[TestWith(['block', 5, 2500])]
    #[TestWith(['block', 0, 0])]
    #[TestWith(['tool', 5, 3500])]
    public function the_reserved_tokens_are_the_most_that_the_mode_can_add_to_a_turn(string $mode, int $limit, int $tokens): void
    {
        config(['support.articles.mode' => $mode, 'support.articles.context.limit' => $limit]);

        $this->assertSame($tokens, RetrieveHelpArticles::reservedTokens());
    }

    #[Test]
    public function the_block_of_a_message_uses_its_search_question(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1]);

        $retrieved = RetrieveHelpArticles::make()->forQuestion(Channel::UserApp, SearchQuestionData::fromArray(['text' => self::QUESTION, 'origin' => SearchQuestionOrigin::Written]));

        $this->assertSame(['pay-an-unpaid-trip'], $retrieved->slugs());
    }

    /**
     * The two parts point to [1, 0] and [0, 1]. One request has the two texts, and the lists take turns in the block.
     */
    #[Test]
    public function a_divided_message_makes_one_embedding_request_and_each_part_has_its_turn_in_the_block(): void
    {
        $this->article('payment-methods', [1, 0.1]);
        $this->article('a-refused-payment', [1, 0.2]);
        $this->article('change-your-account-details', [0.1, 1]);
        $this->withParts();
        config(['support.articles.sub_questions.limit' => 3]);

        $retrieved = $this->divided();

        $this->assertSame(['payment-methods', 'change-your-account-details', 'a-refused-payment'], $retrieved->slugs());
        $this->assertSame([RetrievalStatus::Completed, [], []], [$retrieved->status, $retrieved->empty_parts, $retrieved->failed_parts]);
        $this->assertSame(RetrieveHelpArticles::estimatedTokens($retrieved->chunks), $retrieved->estimated_tokens);
        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs === ['can i pay in cash?', 'how do i change my email address?']);
        Embeddings::assertNotGenerated(fn (EmbeddingsPrompt $prompt): bool => count($prompt->inputs) === 1);
    }

    #[Test]
    public function the_block_of_a_divided_message_has_its_own_limit_and_a_part_alone_does_not_fill_it(): void
    {
        foreach ([0.1, 0.2, 0.3] as $index => $second) {
            $this->article("payment-{$index}", [1, $second]);
        }

        $this->withParts();
        config(['support.articles.context.limit' => 2, 'support.articles.sub_questions.limit' => 6]);

        $retrieved = $this->divided();

        $this->assertSame(['payment-0', 'payment-1'], $retrieved->slugs());
        $this->assertSame(['How do I change my email address?'], $retrieved->empty_parts);
    }

    #[Test]
    public function a_chunk_that_two_parts_find_is_in_the_block_one_time(): void
    {
        $this->article('payment-methods', [1, 1]);
        $this->withParts();

        $this->assertCount(1, $this->divided()->chunks);
    }

    #[Test]
    public function a_part_whose_article_is_an_admin_policy_gives_no_chunk_to_a_rider(): void
    {
        $this->article('payment-methods', [1, 0.1]);
        $this->article('account-policy', [0, 1], audience: HelpArticleAudience::Admin);
        $this->withParts();

        $retrieved = $this->divided();

        $this->assertSame(['payment-methods'], $retrieved->slugs());
        $this->assertSame(['How do I change my email address?'], $retrieved->empty_parts);
    }

    /**
     * With the embedding provider down, each part has its keyword search. One part has a word in an article, and the other
     * one has none.
     */
    #[Test]
    public function when_the_search_of_one_part_fails_the_other_part_keeps_its_chunks(): void
    {
        $this->article('payment-methods', [1, 0], ['body' => 'No cash.']);
        EmbedTexts::mock()->shouldReceive('handle')->once()->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));
        Log::shouldReceive('warning')->once()->with('The embedding provider failed. The help articles were searched by keywords only.', Mockery::type('array'));
        Log::shouldReceive('warning')->once()->with('The retrieval of help articles failed for a part of a message.', ['channel' => 'user-app', 'parts' => 2, 'failed' => 1]);

        $retrieved = $this->divided();

        $this->assertSame([RetrievalStatus::KeywordsOnly, ['payment-methods']], [$retrieved->status, $retrieved->slugs()]);
        $this->assertSame([[], ['How do I change my email address?']], [$retrieved->empty_parts, $retrieved->failed_parts]);
    }

    #[Test]
    public function when_the_search_of_each_part_fails_the_retrieval_is_unavailable(): void
    {
        EmbedTexts::mock()->shouldReceive('handle')->once()->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $this->assertSame(RetrievalStatus::Unavailable, $this->divided()->status);
    }

    #[Test]
    public function each_part_has_its_own_reranking_and_one_failure_is_in_the_result(): void
    {
        config(['support.articles.rerank.enabled' => true]);
        $this->article('payment-methods', [1, 0.1]);
        $this->article('change-your-account-details', [0.1, 1]);
        $this->withParts();
        $queries = [];
        Reranking::fake(function (RerankingPrompt $prompt) use (&$queries): array {
            $queries[] = $prompt->query;

            return $prompt->query === 'Can I pay in cash?'
                ? array_map(fn (int $index): RankedDocument => new RankedDocument($index, $prompt->documents[$index], 0.9), array_keys($prompt->documents))
                : throw RateLimitedException::forProvider('voyageai');
        });

        $retrieved = $this->divided();

        $this->assertSame(['Can I pay in cash?', 'How do I change my email address?'], $queries);
        $this->assertTrue($retrieved->rerank_failed);
        $this->assertCount(2, $retrieved->chunks);
    }

    private function withParts(): void
    {
        FakeVectors::fake(['can i pay in cash?' => [1, 0], 'how do i change my email address?' => [0, 1]]);
    }

    private function divided(): RetrievedHelpArticlesData
    {
        return RetrieveHelpArticles::make()->forQuestion(Channel::UserApp, SearchQuestionData::fromArray([
            'text' => 'Can I pay in cash, and how do I change my email address?',
            'parts' => ['Can I pay in cash?', 'How do I change my email address?'],
        ]));
    }

    #[Test]
    public function a_message_that_needs_no_article_makes_no_search_and_the_switch_of_the_block_comes_first(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        Embeddings::fake()->preventStrayEmbeddings();
        $search = SearchQuestionData::fromArray(['text' => self::QUESTION, 'origin' => SearchQuestionOrigin::Written, 'needs_help_articles' => false]);

        $notNeeded = RetrieveHelpArticles::make()->forQuestion(Channel::UserApp, $search);
        config(['support.articles.context.limit' => 0]);
        $off = RetrieveHelpArticles::make()->forQuestion(Channel::UserApp, $search);

        $this->assertSame([RetrievalStatus::NotNeeded, []], [$notNeeded->status, $notNeeded->chunks]);
        $this->assertSame(RetrievalStatus::Off, $off->status);
        Embeddings::assertNothingGenerated();
    }

    /**
     * @param  list<float|int>  $direction
     * @param  array<string, mixed>  $attributes
     */
    private function article(string $slug, array $direction, array $attributes = [], HelpArticleAudience $audience = HelpArticleAudience::Rider): HelpArticle
    {
        return HelpArticle::factory()->forAudience($audience)->withChunk(FakeVectors::vector($direction))->create(['slug' => $slug, ...$attributes]);
    }
}
