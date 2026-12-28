<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Prompts\RerankingPrompt;
use Laravel\Ai\Reranking;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Tests\Support\FakeScores;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\SearchHelpArticleChunks;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\HelpArticleChunkSearchResultData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Enums\ChunkSearchOrigin;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The first stage with a hypothetical answer (HyDE, ADR 0054). The question has the direction [1, 0], and the hypothetical
 * answer has the direction [0, 1]. So a chunk near [0, 1] is a chunk that only the hypothetical answer finds.
 */
class HydeSearchTest extends TestCase
{
    use RefreshDatabase;

    private const string QUESTION = 'Cash?';

    private const string ANSWER = 'You can pay in cash.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.search.min_similarity' => 0.5]);
        FakeVectors::fake(['cash?' => [1, 0], self::ANSWER => [0, 1]]);
    }

    /**
     * @param  list<string>  $inputs
     * @param  list<string>  $expected
     */
    #[Test]
    #[TestWith(['off', ['cash?'], ['near the question']])]
    #[TestWith(['replace', [self::ANSWER], ['near the answer']])]
    #[TestWith(['add', ['cash?', self::ANSWER], ['near the question', 'near the answer']])]
    public function the_mode_selects_the_vectors_of_the_first_stage_and_one_request_has_them(string $mode, array $inputs, array $expected): void
    {
        config(['support.articles.hyde.mode' => $mode]);
        $this->chunk([1, 0.1], 'near the question');
        $this->chunk([0.1, 1], 'near the answer');

        $this->assertSame($expected, $this->contents($this->search()));
        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs === $inputs);
        Embeddings::assertNotGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs !== $inputs);
    }

    /**
     * The chunk in the middle is second in each of the two lists, and the other two are first in one list only.
     */
    #[Test]
    public function in_the_mode_add_a_chunk_in_the_two_lists_is_first(): void
    {
        config(['support.articles.hyde.mode' => 'add']);
        $this->chunk([1, 0], 'near the question');
        $this->chunk([0, 1], 'near the answer');
        $this->chunk([1, 1], 'near the two');

        $this->assertSame(['near the two', 'near the question', 'near the answer'], $this->contents($this->search()));
        $this->assertCount(1, $this->search(limit: 1)->chunks);
    }

    #[Test]
    #[TestWith(['replace'])]
    #[TestWith(['add'])]
    public function the_reranker_reads_the_words_of_the_user_and_never_the_hypothetical_answer(string $mode): void
    {
        config(['support.articles.hyde.mode' => $mode, 'support.articles.rerank' => ['enabled' => true, 'candidates' => 20, 'min_score' => 0.5, 'timeout' => 3]]);
        $this->chunk([0.1, 1], 'by card only');
        $this->chunk([0.2, 1], 'a different rule');
        FakeScores::fake(['by card only' => 0.6, 'a different rule' => 0.4]);

        $this->assertSame(['by card only'], $this->contents($this->search()));
        Reranking::assertReranked(fn (RerankingPrompt $prompt): bool => $prompt->query === self::QUESTION);
        Reranking::assertNotReranked(fn (RerankingPrompt $prompt): bool => str_contains($prompt->query, 'You can pay'));
    }

    #[Test]
    #[TestWith(['replace'])]
    #[TestWith(['add'])]
    public function a_chunk_of_an_admin_policy_is_never_in_the_result_of_a_rider(string $mode): void
    {
        config(['support.articles.hyde.mode' => $mode]);
        $this->chunk([0, 1], 'policy', HelpArticleAudience::Admin);
        $this->chunk([1, 0], 'second policy', HelpArticleAudience::Admin);

        $this->assertSame([], $this->contents($this->search()));
        $this->assertContains('policy', $this->contents($this->search(Channel::AdminPanel)));
    }

    /**
     * The invented text has the word "pay", and the question does not. So a chunk with only this word must not be found.
     */
    #[Test]
    public function after_a_failure_of_the_embedding_provider_the_keyword_search_reads_the_question(): void
    {
        config(['support.articles.hyde.mode' => 'replace']);
        $this->chunk([1, 0], 'No cash.');
        $this->chunk([1, 0], 'Pay with a card.');
        EmbedTexts::mock()->shouldReceive('handle')->once()->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $result = $this->search();

        $this->assertSame([ChunkSearchOrigin::Keyword, ['No cash.']], [$result->origin, $this->contents($result)]);
    }

    /**
     * @param  list<float|int>  $direction
     */
    private function chunk(array $direction, string $content, HelpArticleAudience $audience = HelpArticleAudience::Rider): void
    {
        HelpArticleChunk::factory()->for(HelpArticle::factory()->forAudience($audience)->create(), 'article')->at(0, $content)->withVector(FakeVectors::vector($direction))->create(['audience' => $audience]);
    }

    private function search(Channel $channel = Channel::UserApp, ?int $limit = null): HelpArticleChunkSearchResultData
    {
        return SearchHelpArticleChunks::make()->handle($channel, HelpArticleSearchData::fromArray([
            'question' => self::QUESTION,
            'hypothetical_answer' => self::ANSWER,
            'limit' => $limit,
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
