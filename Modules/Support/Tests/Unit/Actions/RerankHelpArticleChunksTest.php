<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Prompts\RerankingPrompt;
use Laravel\Ai\Reranking;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Actions\RerankTexts;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Exceptions\RerankingInputTooLargeException;
use Modules\Ai\Tests\Support\FakeScores;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Actions\SearchHelpArticleChunks;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\HelpArticleChunkSearchResultData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Enums\ChunkSearchOrigin;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * The second stage of the search (ADR 0052). The vectors decide the first stage, and FakeScores decides the reranker. The
 * question has the direction [1, 0]: a chunk with [1, 0.2] is near, and a chunk with [1, 2] is below the minimum
 * similarity.
 */
class RerankHelpArticleChunksTest extends TestCase
{
    use RefreshDatabase;

    private const string QUESTION = 'How do I pay it?';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'support.articles.search.min_similarity' => 0.5,
            'support.articles.rerank' => ['enabled' => true, 'candidates' => 20, 'min_score' => 0.5, 'timeout' => 3],
        ]);
        FakeVectors::fake(['how do i pay it?' => [1, 0]]);
    }

    #[Test]
    public function the_reranker_sets_the_order_and_a_chunk_below_the_minimum_similarity_can_be_first(): void
    {
        $article = HelpArticle::factory()->create(['title' => 'Settle an unpaid trip']);
        $this->chunk($article, 0, [1, 0], 'nearest', ['heading' => 'The steps']);
        $this->chunk($article, 1, [1, 0.2], 'second');
        $this->chunk($article, 2, [1, 2], 'far');
        FakeScores::fake(['nearest' => 0.6, 'second' => 0.2, 'far' => 0.9]);

        $result = $this->search();

        $this->assertSame(['far', 'nearest'], $this->contents($result), 'The second chunk is below the minimum score.');
        $this->assertSame([0.9, 0.6], array_map(fn (FoundHelpArticleChunkData $found): ?float => $found->score, $result->chunks));
        $this->assertEqualsWithDelta(0.447, $result->chunks[0]->similarity, 0.001);
        $this->assertSame([ChunkSearchOrigin::Vector, true, false], [$result->origin, $result->reranked, $result->rerank_failed]);
        Reranking::assertReranked(fn (RerankingPrompt $prompt): bool => $prompt->query === self::QUESTION
            && $prompt->documents[0] === "Settle an unpaid trip > The steps\n\nnearest"
            && $prompt->timeout === 3);
    }

    #[Test]
    public function the_limit_comes_after_the_reranker_and_the_candidates_have_their_own_limit(): void
    {
        config(['support.articles.rerank.candidates' => 3]);
        $article = HelpArticle::factory()->create();

        foreach (['a', 'b', 'c', 'd'] as $position => $name) {
            $this->chunk($article, $position, [1, $position / 10], "chunk {$name}");
        }

        FakeScores::fake(['chunk a' => 0.6, 'chunk b' => 0.7, 'chunk c' => 0.8, 'chunk d' => 0.9]);

        $this->assertSame(['chunk c'], $this->contents($this->search(limit: 1)));
        $this->assertSame(['chunk c', 'chunk b', 'chunk a'], $this->contents($this->search(limit: 10)), 'The fourth chunk was not a candidate.');
    }

    #[Test]
    public function no_chunk_at_the_minimum_score_is_an_empty_result_and_not_the_order_of_the_search(): void
    {
        $this->twoChunks();
        FakeScores::fake(['near' => 0.49, 'second' => 0.1]);

        $result = $this->search();

        $this->assertSame([[], true], [$result->chunks, $result->reranked]);
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_failed_reranker_leaves_the_order_of_the_search_with_its_minimum_and_writes_one_warning(Throwable $error): void
    {
        $this->twoChunks();
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 2], 'far');
        RerankTexts::mock()->shouldReceive('handle')->once()->andThrow($error);
        Log::shouldReceive('info');
        Log::shouldReceive('warning')->once()->with('The reranker failed. The help articles have the order of the search.', [
            'channel' => 'user-app',
            'exception' => $error::class,
            'candidates' => 3,
        ]);

        $result = $this->search();

        $this->assertSame(['near', 'second'], $this->contents($result));
        $this->assertSame([false, true, null], [$result->reranked, $result->rerank_failed, $result->chunks[0]->score]);
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function failures(): array
    {
        return [
            'a provider that fails' => [new AiProviderUnavailableException(new Exception('Rate limit exceeded.'))],
            'a provider that is too slow' => [new AiProviderTimeoutException(new Exception('cURL error 28'))],
            'a question that is too long' => [RerankingInputTooLargeException::forLimit('The query', 9_000, 8_000)],
        ];
    }

    #[Test]
    public function one_candidate_makes_no_request_and_keeps_the_minimum_similarity(): void
    {
        $this->assertCount(0, $this->search()->chunks);

        $this->chunk(HelpArticle::factory()->create(), 0, [1, 2], 'far');
        $this->assertCount(0, $this->search()->chunks);

        HelpArticleChunk::query()->delete();

        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'near');
        $this->assertSame(['near'], $this->contents($this->search()));

        Reranking::assertNothingReranked();
    }

    #[Test]
    public function after_a_failure_of_the_embedding_provider_the_reranker_does_not_run(): void
    {
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'Tap Pay to settle the trip.');
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'Pay with a card.');
        EmbedTexts::mock()->shouldReceive('handle')->once()->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $result = $this->search();

        $this->assertSame([ChunkSearchOrigin::Keyword, 2, false], [$result->origin, count($result->chunks), $result->rerank_failed]);
        Reranking::assertNothingReranked();
    }

    #[Test]
    public function a_search_with_its_own_minimum_similarity_measures_the_first_stage(): void
    {
        $this->twoChunks();

        $this->assertSame(['near', 'second'], $this->contents($this->search(minSimilarity: 0.0)));
        Reranking::assertNothingReranked();
    }

    #[Test]
    public function the_reranker_never_gets_a_text_that_the_channel_cannot_read(): void
    {
        $this->twoChunks();
        $this->chunk(HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(), 0, [1, 0], 'policy');
        FakeScores::fake(['near' => 0.6, 'second' => 0.7, 'policy' => 0.9]);

        $this->assertSame(['second', 'near'], $this->contents($this->search()));
        Reranking::assertNotReranked(fn (RerankingPrompt $prompt): bool => $prompt->documentsContain('policy'));

        $this->assertSame(['policy', 'second', 'near'], $this->contents($this->search(channel: Channel::AdminPanel)));
    }

    #[Test]
    public function a_hybrid_mode_gives_its_merged_list_to_the_reranker(): void
    {
        config(['support.articles.search.mode' => 'hybrid_all']);
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'near');
        $this->chunk(HelpArticle::factory()->create(), 0, [-1, 0], 'Pay the trip.');
        FakeScores::fake(['near' => 0.6, 'Pay the trip.' => 0.9]);

        $result = $this->search();

        $this->assertSame([ChunkSearchOrigin::Hybrid, ['Pay the trip.', 'near']], [$result->origin, $this->contents($result)]);
    }

    #[Test]
    public function the_block_and_the_search_page_have_the_order_of_the_reranker(): void
    {
        config(['support.articles.context.limit' => 1]);
        $this->twoChunks();
        FakeScores::fake(['near' => 0.6, 'second' => 0.7]);

        $block = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUESTION);
        $page = SearchHelpArticles::make()->handle(Channel::UserApp, HelpArticleSearchData::fromArray(['question' => self::QUESTION]));

        $this->assertSame(['second'], array_map(fn (FoundHelpArticleChunkData $found): string => $found->chunk->content, $block->chunks));
        $this->assertSame([0.7, false], [$block->firstScore(), $block->rerank_failed]);
        $this->assertSame([[0.7, 0.6], true], [array_map(fn ($found): ?float => $found->score, $page->articles), $page->reranked]);
    }

    private function twoChunks(): void
    {
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'near');
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0.2], 'second');
    }

    /**
     * @param  list<float|int>  $direction
     * @param  array<string, mixed>  $attributes
     */
    private function chunk(HelpArticle $article, int $position, array $direction, string $content, array $attributes = []): void
    {
        HelpArticleChunk::factory()->for($article, 'article')->at($position, $content)->withVector(FakeVectors::vector($direction))->create($attributes);
    }

    private function search(Channel $channel = Channel::UserApp, ?int $limit = null, ?float $minSimilarity = null): HelpArticleChunkSearchResultData
    {
        return SearchHelpArticleChunks::make()->handle($channel, HelpArticleSearchData::fromArray([
            'question' => self::QUESTION,
            'limit' => $limit,
            'min_similarity' => $minSimilarity,
        ]));
    }

    /**
     * @return list<string>
     */
    private function contents(HelpArticleChunkSearchResultData $result): array
    {
        return array_map(fn (FoundHelpArticleChunkData $found): string => $found->chunk->content, $result->chunks);
    }
}
