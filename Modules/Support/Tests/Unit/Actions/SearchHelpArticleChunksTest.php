<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\SearchHelpArticleChunks;
use Modules\Support\Actions\SearchHelpArticleChunksByKeyword;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\HelpArticleChunkSearchResultData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Enums\ChunkSearchMode;
use Modules\Support\Enums\ChunkSearchOrigin;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;
use ValueError;

/**
 * The vectors are fixed directions (FakeVectors). The question "how do i pay it?" has the direction [1, 0]. The
 * similarity of a chunk is then the cosine of its direction and [1, 0]: [1, 0.2] is 0.981, [1, 1] is 0.707, and
 * [0, 1] is 0. The tests prove the query: the audience filter, the current model, the minimum, the limit, and the
 * sequence. They do not prove that the embedding model is good.
 */
class SearchHelpArticleChunksTest extends TestCase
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
    public function the_nearest_chunk_is_first_and_each_result_has_its_similarity_and_its_article(): void
    {
        $article = HelpArticle::factory()->create(['slug' => 'pay-an-unpaid-trip']);
        $this->chunk($article, 0, [1, 1], 'A far part.');
        $this->chunk($article, 1, [1, 0.2], 'A near part.');

        $result = $this->search();

        $this->assertSame(['A near part.', 'A far part.'], $this->contents($result));
        $this->assertEqualsWithDelta(0.981, $result->chunks[0]->similarity, 0.001);
        $this->assertEqualsWithDelta(0.707, $result->chunks[1]->similarity, 0.001);
        $this->assertSame('pay-an-unpaid-trip', $result->chunks[0]->chunk->article->slug);
        $this->assertSame(1, $result->chunks[0]->chunk->position);
    }

    #[Test]
    public function a_chunk_below_the_minimum_similarity_is_not_in_the_result(): void
    {
        $article = HelpArticle::factory()->create();
        $this->chunk($article, 0, [1, 0.2], 'near');
        $this->chunk($article, 1, [1, 2], 'far');

        $this->assertSame(['near'], $this->contents($this->search()));
        $this->assertSame(['near', 'far'], $this->contents($this->search(minSimilarity: 0.0)));
    }

    #[Test]
    public function no_chunk_near_enough_is_an_empty_result_and_not_an_error(): void
    {
        $this->chunk(HelpArticle::factory()->create(), 0, [0, 1]);

        $result = $this->search();

        $this->assertSame([], $result->chunks);
        $this->assertSame(0.5, $result->min_similarity);
    }

    #[Test]
    public function the_limit_is_the_given_limit_and_never_above_the_most_chunks_of_a_search(): void
    {
        config(['support.articles.search.max_chunks' => 4]);
        $article = HelpArticle::factory()->create();

        foreach (range(0, 5) as $position) {
            $this->chunk($article, $position, [1, $position / 100], "chunk {$position}");
        }

        $this->assertSame(['chunk 0', 'chunk 1'], $this->contents($this->search(limit: 2)));
        $this->assertSame(4, $this->search()->limit);
        $this->assertCount(4, $this->search(limit: 50)->chunks);
    }

    #[Test]
    public function a_chunk_with_a_vector_of_a_different_model_is_not_in_the_result(): void
    {
        $article = HelpArticle::factory()->create();
        $this->chunk($article, 0, [1, 0], 'current');
        $this->chunk($article, 1, [1, 0], 'other model', ['embedding_model' => 'voyage-3.5']);

        $this->assertSame(['current'], $this->contents($this->search()));
    }

    /**
     * The chunk of the admin policy is the nearest chunk in each case. The user app and the driver app must not get
     * it.
     *
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('channels')]
    public function each_channel_gets_only_its_audiences_also_when_a_chunk_of_an_admin_policy_is_the_nearest(Channel $channel, array $expected): void
    {
        $this->chunk(HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(), 0, [1, 0], 'admin');
        $this->chunk(HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(), 0, [1, 0.1], 'rider');
        $this->chunk(HelpArticle::factory()->forAudience(HelpArticleAudience::Driver)->create(), 0, [1, 0.2], 'driver');
        $this->chunk(HelpArticle::factory()->forAudience(HelpArticleAudience::AllUsers)->create(), 0, [1, 0.3], 'all users');

        $this->assertSame($expected, $this->contents($this->search(channel: $channel)));
    }

    /**
     * @return array<string, array{Channel, list<string>}>
     */
    public static function channels(): array
    {
        return [
            'the user app' => [Channel::UserApp, ['rider', 'all users']],
            'the driver app' => [Channel::DriverApp, ['driver', 'all users']],
            'the admin panel' => [Channel::AdminPanel, ['admin', 'rider', 'driver', 'all users']],
        ];
    }

    #[Test]
    public function an_old_chunk_of_an_article_that_was_an_admin_policy_is_not_in_the_result_of_a_rider(): void
    {
        $article = HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create();
        $this->chunk($article, 0, [1, 0], 'An old chunk of the time when the article was an admin policy.', ['audience' => HelpArticleAudience::Admin]);

        $this->assertSame([], $this->search(channel: Channel::UserApp)->chunks);
    }

    /**
     * The limit is 1, and the hidden chunk is the nearest. A filter after the query would give an empty result.
     */
    #[Test]
    public function the_nearest_chunk_of_an_article_that_became_an_admin_policy_does_not_take_a_place_of_the_limit(): void
    {
        $policy = HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create();
        $this->chunk($policy, 0, [1, 0], 'A chunk of the time when the policy was a rider article.', ['audience' => HelpArticleAudience::Rider]);
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0.2], 'A rider article.');

        $this->assertSame(['A rider article.'], $this->contents($this->search(channel: Channel::UserApp, limit: 1)));
        $this->assertSame(['A chunk of the time when the policy was a rider article.'], $this->contents($this->search(channel: Channel::AdminPanel, limit: 1)));
    }

    #[Test]
    public function the_question_is_normalized_and_embedded_one_time_as_a_query(): void
    {
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0]);

        $result = $this->search('  How do I   PAY it?');

        $this->assertSame(self::QUESTION, $result->question);
        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs === [self::QUESTION]
            && $prompt->providerOptions['input_type'] === 'query');
    }

    #[Test]
    public function a_result_has_no_vector(): void
    {
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0]);

        $chunk = $this->search()->chunks[0]->chunk;

        $this->assertArrayNotHasKey('embedding', $chunk->getAttributes());
    }

    #[Test]
    #[DataProvider('providerErrors')]
    public function when_the_ai_provider_fails_the_keyword_search_gives_the_chunks_and_one_warning_is_in_the_log(Throwable $error): void
    {
        $this->chunk(HelpArticle::factory()->create(), 0, [0, 1], 'Tap Pay to settle the trip.');
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'A near chunk with no word of the question.');
        $this->chunk(HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(), 0, [1, 0], 'Pay: an admin policy.');
        EmbedTexts::mock()->shouldReceive('handle')->once()->andThrow($error);
        Log::shouldReceive('warning')->once()->with('The embedding provider failed. The help articles were searched by keywords only.', [
            'channel' => 'user-app',
            'exception' => $error::class,
            'chunks' => 1,
        ]);

        $result = $this->search();

        $this->assertSame(ChunkSearchOrigin::Keyword, $result->origin);
        $this->assertSame(['Tap Pay to settle the trip.'], $this->contents($result));
        $this->assertNull($result->chunks[0]->similarity);
        $this->assertSame([self::QUESTION, 0, 0.0], [$result->question, $result->tokens, $result->cost_usd]);
    }

    /**
     * No near chunk is a result of the vector search. It is not a reason to search by keywords.
     */
    #[Test]
    public function a_vector_search_that_works_makes_no_keyword_search_also_when_it_finds_nothing(): void
    {
        SearchHelpArticleChunksByKeyword::mock()->shouldNotReceive('handle');
        $this->chunk(HelpArticle::factory()->create(), 0, [0, 1], 'Tap Pay to settle the trip.');

        $result = $this->search();

        $this->assertSame([ChunkSearchOrigin::Vector, []], [$result->origin, $result->chunks]);
    }

    #[Test]
    #[DataProvider('providerErrors')]
    public function when_the_ai_provider_fails_and_no_chunk_has_a_word_of_the_question_the_search_fails(Throwable $error): void
    {
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'Your licence is a photo.');
        EmbedTexts::mock()->shouldReceive('handle')->andThrow($error);

        try {
            $this->search();
            $this->fail('The search did not fail.');
        } catch (HelpArticleSearchUnavailableException $exception) {
            $this->assertSame($error, $exception->getPrevious());
        }
    }

    /**
     * The two lists: [near, second] by meaning, and [both words, second] by keywords. "second" is in both.
     */
    #[Test]
    public function the_mode_hybrid_all_merges_the_two_lists_and_a_keyword_chunk_enters_below_the_minimum_similarity(): void
    {
        config(['support.articles.search.mode' => 'hybrid_all']);
        $article = HelpArticle::factory()->create();
        $this->chunk($article, 0, [1, 0], 'near');
        $this->chunk($article, 1, [1, 0.2], 'Pay the trip.');
        $this->chunk($article, 2, [0, 1], 'Pay, pay, and pay.');

        $result = $this->search();

        $this->assertSame(ChunkSearchOrigin::Hybrid, $result->origin);
        $this->assertSame(['Pay the trip.', 'near', 'Pay, pay, and pay.'], $this->contents($result));
        $this->assertEqualsWithDelta(0.0, $result->chunks[2]->similarity, 0.001);
        $this->assertSame(['Pay the trip.'], $this->contents($this->search(limit: 1)), 'The limit comes after the merge.');
    }

    #[Test]
    public function a_merge_embeds_the_question_one_time_only(): void
    {
        config(['support.articles.search.mode' => 'hybrid_all']);
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'Pay the trip.');
        $requests = 0;
        Event::listen(EmbeddingsGenerated::class, function () use (&$requests): void {
            $requests++;
        });

        $this->assertSame(ChunkSearchOrigin::Hybrid, $this->search()->origin);
        $this->assertSame(1, $requests);
    }

    #[Test]
    public function the_weight_of_the_keyword_list_is_the_weight_of_the_configuration(): void
    {
        config(['support.articles.search.mode' => 'hybrid_all', 'support.articles.search.hybrid.keyword_weight' => 0.0]);
        $article = HelpArticle::factory()->create();
        $this->chunk($article, 0, [1, 0], 'near');
        $this->chunk($article, 1, [1, 0.2], 'Pay the trip.');

        $this->assertSame(['near', 'Pay the trip.'], $this->contents($this->search()));
    }

    #[Test]
    public function the_mode_hybrid_exact_makes_no_keyword_query_for_a_question_with_no_exact_term(): void
    {
        config(['support.articles.search.mode' => 'hybrid_exact']);
        SearchHelpArticleChunksByKeyword::mock()->shouldNotReceive('handle', 'forExactTerms');
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'near');

        $result = $this->search();

        $this->assertSame([ChunkSearchOrigin::Vector, ['near']], [$result->origin, $this->contents($result)]);
    }

    #[Test]
    public function the_mode_hybrid_exact_finds_the_chunk_with_the_exact_term_and_not_a_chunk_with_one_word_of_it(): void
    {
        config(['support.articles.search.mode' => 'hybrid_exact']);
        FakeVectors::fake(['what is expired_card?' => [1, 0]]);
        $article = HelpArticle::factory()->create();
        $this->chunk($article, 0, [0, 1], 'Add a card to pay.');
        $this->chunk($article, 1, [0, 1], '| `expired_card` | Use a different card. |');

        $result = $this->search('What is expired_card?');

        $this->assertSame([ChunkSearchOrigin::Hybrid, ['| `expired_card` | Use a different card. |']], [$result->origin, $this->contents($result)]);
    }

    /**
     * A small model wrote the question and changed the code. The words of the user still have it.
     */
    #[Test]
    public function the_exact_terms_come_from_the_words_of_the_user_and_not_from_a_written_question(): void
    {
        config(['support.articles.search.mode' => 'hybrid_exact']);
        $this->chunk(HelpArticle::factory()->create(), 0, [0, 1], 'The code expired_card.');

        $result = SearchHelpArticleChunks::make()->handle(Channel::UserApp, HelpArticleSearchData::fromArray([
            'question' => self::QUESTION,
            'user_text' => 'And expired_card?',
        ]));

        $this->assertSame(['The code expired_card.'], $this->contents($result));
    }

    #[Test]
    public function an_exact_term_with_no_chunk_gives_the_complete_vector_search(): void
    {
        config(['support.articles.search.mode' => 'hybrid_exact', 'support.articles.search.hybrid.candidates' => 1]);
        FakeVectors::fake(['do_not_honor' => [1, 0]]);
        $article = HelpArticle::factory()->create();
        $this->chunk($article, 0, [1, 0], 'near');
        $this->chunk($article, 1, [1, 0.2], 'second');

        $result = $this->search('do_not_honor');

        $this->assertSame([ChunkSearchOrigin::Vector, ['near', 'second']], [$result->origin, $this->contents($result)]);
    }

    /**
     * The policy has the exact term, and it is the nearest chunk too.
     */
    #[Test]
    #[DataProvider('hybridModes')]
    public function an_exact_term_of_an_admin_policy_never_gives_its_chunk_to_a_rider(ChunkSearchMode $mode): void
    {
        config(['support.articles.search.mode' => $mode->value]);
        FakeVectors::fake(['driver_application' => [1, 0]]);
        $this->chunk(HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(), 0, [1, 0], 'The category driver_application.');
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0.2], 'A rider article.');

        $this->assertSame(['A rider article.'], $this->contents($this->search('driver_application')));
        $this->assertContains('The category driver_application.', $this->contents($this->search('driver_application', Channel::AdminPanel)));
    }

    #[Test]
    #[DataProvider('hybridModes')]
    public function a_merge_has_no_chunk_with_a_vector_of_a_different_model(ChunkSearchMode $mode): void
    {
        config(['support.articles.search.mode' => $mode->value]);
        FakeVectors::fake(['expired_card' => [1, 0]]);
        $this->chunk(HelpArticle::factory()->create(), 0, [1, 0], 'The code expired_card.', ['embedding_model' => 'voyage-3.5']);

        $this->assertSame([], $this->search('expired_card')->chunks);
    }

    #[Test]
    #[DataProvider('hybridModes')]
    public function when_the_ai_provider_fails_a_hybrid_mode_uses_the_fallback(ChunkSearchMode $mode): void
    {
        config(['support.articles.search.mode' => $mode->value]);
        $this->chunk(HelpArticle::factory()->create(), 0, [0, 1], 'Tap Pay to settle the trip.');
        EmbedTexts::mock()->shouldReceive('handle')->once()->andThrow(new AiProviderUnavailableException(new Exception('Rate limit exceeded.')));

        $result = $this->search();

        $this->assertSame([ChunkSearchOrigin::Keyword, ['Tap Pay to settle the trip.']], [$result->origin, $this->contents($result)]);
        $this->assertNull($result->chunks[0]->similarity);
    }

    /**
     * @return array<string, array{ChunkSearchMode}>
     */
    public static function hybridModes(): array
    {
        return ['each question' => [ChunkSearchMode::HybridAll], 'an exact term only' => [ChunkSearchMode::HybridExact]];
    }

    #[Test]
    public function the_default_mode_is_the_vector_search_and_a_value_that_is_not_a_mode_is_an_error(): void
    {
        $this->assertSame(ChunkSearchMode::Vector, ChunkSearchMode::configured());

        config(['support.articles.search.mode' => 'hybrid']);
        $this->expectException(ValueError::class);

        ChunkSearchMode::configured();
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
     * @param  list<float|int>  $direction
     * @param  array<string, mixed>  $attributes
     */
    private function chunk(HelpArticle $article, int $position, array $direction, ?string $content = null, array $attributes = []): void
    {
        HelpArticleChunk::factory()->for($article, 'article')->at($position, $content)->withVector(FakeVectors::vector($direction))->create($attributes);
    }

    private function search(string $question = self::QUESTION, Channel $channel = Channel::UserApp, ?int $limit = null, ?float $minSimilarity = null): HelpArticleChunkSearchResultData
    {
        return SearchHelpArticleChunks::make()->handle($channel, HelpArticleSearchData::fromArray([
            'question' => $question,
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
