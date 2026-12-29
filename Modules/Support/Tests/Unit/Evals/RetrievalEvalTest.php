<?php

namespace Modules\Support\Tests\Unit\Evals;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Reranking;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Data\EmbeddedTextsData;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRunner;
use Modules\Ai\Evals\Metric;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\DatasetNotValidException;
use Modules\Ai\Tests\Support\FakeScores;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use Modules\Support\Agents\SearchQuestionAgent;
use Modules\Support\Agents\SubQuestionAgent;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Evals\RetrievalEval;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\ChunkerVersion;
use Modules\Support\HelpArticles\FixedSizeChunker;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The retrieval eval with fake vectors: the question "How do I pay it?" points to [1, 0], so an article with [1, 0.1]
 * is nearer than an article with [1, 0.5]. Each test decides the sequence of the articles, and the case decides which
 * articles it accepts.
 */
class RetrievalEvalTest extends TestCase
{
    use RefreshDatabase;

    private const string QUESTION = 'How do I pay it?';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'support.articles.context.limit' => 3,
            'support.articles.context.max_tokens' => 2500,
            'support.articles.search.min_similarity' => 0.5,
        ]);
        FakeVectors::fake(['how do i pay it?' => [1, 0]]);
    }

    #[Test]
    public function an_accepted_article_first_in_the_block_is_a_hit_at_1_and_at_k(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        $this->article('a-refused-payment', [1, 0.3]);

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertTrue($result->passed());
        $this->assertSame(['hit_at_1', 'hit_at_k', 'readable'], $result->scores->pluck('name')->all());
        $this->assertSame(['pay-an-unpaid-trip'], $result->score('hit_at_1')?->output);
    }

    #[Test]
    public function an_accepted_article_in_the_block_that_is_not_first_is_a_hit_at_k_only(): void
    {
        $this->article('a-refused-payment', [1, 0.1]);
        $this->article('pay-an-unpaid-trip', [1, 0.3]);

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertFalse($result->score('hit_at_1')?->passed);
        $this->assertSame(['a-refused-payment'], $result->score('hit_at_1')->output);
        $this->assertTrue($result->score('hit_at_k')?->passed);
        $this->assertSame(['a-refused-payment', 'pay-an-unpaid-trip'], $result->score('hit_at_k')->output);
    }

    #[Test]
    public function a_chunk_of_an_accepted_article_is_a_hit_and_the_result_has_each_chunk_of_the_block(): void
    {
        $long = $this->article('refund-policy', [1, 0.4]);
        HelpArticleChunk::factory()->for($long, 'article')->at(3, 'The part about a refund in two parts.')->withVector(FakeVectors::vector([1, 0.1]))->create();
        $this->article('ask-for-a-refund', [1, 0.2]);

        $result = $this->runCase($this->case(['refund-policy']));

        $this->assertTrue($result->passed());
        $this->assertSame(['refund-policy'], $result->score('hit_at_1')?->output);
        $this->assertSame(['refund-policy', 'ask-for-a-refund'], $result->score('hit_at_k')?->output);
        $this->assertSame([
            ['slug' => 'refund-policy', 'position' => 3, 'similarity' => 0.995],
            ['slug' => 'ask-for-a-refund', 'position' => 0, 'similarity' => 0.981],
            ['slug' => 'refund-policy', 'position' => 0, 'similarity' => 0.928],
        ], $result->output->value['block'] ?? null);
        $this->assertSame(['refund-policy', 'ask-for-a-refund'], array_column($result->output->value['ranking'] ?? [], 'slug'));
    }

    #[Test]
    public function a_passage_is_a_hit_when_one_chunk_of_the_block_holds_each_of_its_texts(): void
    {
        $this->article('a-refused-payment', [1, 0.1], attributes: ['body' => "| Code | What to do |\n|---|---|\n| `expired_card` | Add your new card. |"]);

        $result = $this->runCase($this->case(['a-refused-payment'], passage: ['| Code | What to do |', 'Add your new card.']));

        $this->assertTrue($result->passed());
        $this->assertSame(['hit_at_1', 'hit_at_k', 'hit_passage', 'readable'], $result->scores->pluck('name')->all());
    }

    #[Test]
    public function a_passage_that_a_cut_divided_between_two_chunks_is_a_miss_and_names_the_texts_of_the_best_chunk(): void
    {
        $article = $this->article('a-refused-payment', [1, 0.1], attributes: ['body' => '| Code | What to do |']);
        HelpArticleChunk::factory()->for($article, 'article')->at(1, '| `expired_card` | Add your new card. |')->withVector(FakeVectors::vector([1, 0.2]))->create();

        $result = $this->runCase($this->case(['a-refused-payment'], passage: ['| Code | What to do |', '`expired_card`', 'Add your new card.']));

        $this->assertTrue($result->score('hit_at_1')?->passed);
        $this->assertFalse($result->score('hit_passage')?->passed);
        $this->assertSame(['`expired_card`', 'Add your new card.'], $result->score('hit_passage')->output);
    }

    #[Test]
    public function a_message_with_two_parts_is_a_hit_of_the_parts_only_when_the_block_has_the_answer_of_each_part(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1], attributes: ['body' => 'Tap Pay.']);
        $this->article('payment-methods', [1, 0.2], attributes: ['body' => 'A different part of the article.']);
        $case = $this->withParts([
            ['question' => 'How do I pay it?', 'articles' => ['pay-an-unpaid-trip'], 'passage' => ['Tap Pay.']],
            ['question' => 'Can I pay in cash?', 'articles' => ['payment-methods'], 'passage' => ['by card only']],
            ['question' => 'How do I tip my driver?', 'articles' => []],
        ]);

        $before = $this->runCase($case);
        $this->article('request-a-trip', [1, 0.3]);
        HelpArticleChunk::query()->where('content', 'A different part of the article.')->update(['content' => 'Oktopus takes payments by card only.']);
        $after = $this->runCase($case);

        $this->assertTrue($before->score('hit_at_k')?->passed, 'One part is sufficient for hit_at_k.');
        $this->assertFalse($before->score('hit_parts')?->passed);
        $this->assertSame(['1: pay-an-unpaid-trip'], $before->score('hit_parts')->output);
        $this->assertTrue($after->score('hit_parts')?->passed);
        $this->assertSame(['1: pay-an-unpaid-trip', '2: payment-methods'], $after->score('hit_parts')->expected);
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     */
    #[Test]
    #[TestWith([[['question' => 'How do I pay it?', 'articles' => []]]])]
    #[TestWith([[['question' => 'How do I pay it?', 'articles' => []], ['articles' => []]]])]
    #[TestWith([[['question' => 'How do I pay it?', 'articles' => []], ['question' => 'Can I pay in cash?']]])]
    public function a_label_with_one_part_or_with_a_part_that_is_not_complete_is_not_valid(array $parts): void
    {
        $this->expectException(DatasetNotValidException::class);

        RetrievalEval::parts($this->withParts($parts));
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     */
    private function withParts(array $parts): EvalCase
    {
        return new EvalCase('two-pay-and-cash', 'edge', ['channel' => 'user-app', 'question' => self::QUESTION], ['articles' => ['pay-an-unpaid-trip', 'payment-methods'], 'parts' => $parts], 'A note.', 'two_part');
    }

    /**
     * The nearest chunk belongs to the accepted article, so hit_at_1 passes. The passage is in the chunk at rank 3, and the
     * block has two chunks.
     */
    #[Test]
    public function the_rank_of_the_passage_is_its_place_in_the_search_also_behind_a_chunk_of_its_article_and_outside_the_block(): void
    {
        config(['support.articles.context.limit' => 2]);
        $article = $this->article('apply-to-drive', [1, 0.1], attributes: ['body' => 'You keep one account.']);
        $this->article('request-a-trip', [1, 0.2]);
        HelpArticleChunk::factory()->for($article, 'article')->at(1, 'Oktopus gives no fixed time for the review.')->withVector(FakeVectors::vector([1, 0.3]))->create();

        $result = $this->runCase($this->case(['apply-to-drive'], passage: ['no fixed time for the review']));

        $this->assertTrue($result->score('hit_at_1')?->passed);
        $this->assertFalse($result->score('hit_passage')?->passed);
        $this->assertSame(1, $result->output->value['rank'] ?? null);
        $this->assertSame(3, $result->output->value['passage_rank'] ?? null);
    }

    #[Test]
    public function a_passage_below_the_minimum_similarity_has_no_rank_and_a_case_with_no_passage_does_not_store_one(): void
    {
        $this->article('a-refused-payment', [0.2, 1], attributes: ['body' => 'Add your new card.']);

        $below = $this->runCase($this->case(['a-refused-payment'], passage: ['Add your new card.']))->output->value ?? [];
        $without = $this->runCase($this->case(['a-refused-payment']))->output->value ?? [];

        $this->assertArrayHasKey('passage_rank', $below);
        $this->assertNull($below['passage_rank']);
        $this->assertArrayNotHasKey('passage_rank', $without);
    }

    #[Test]
    public function the_metrics_count_each_case_with_a_passage_and_leave_out_an_error_and_a_case_with_none(): void
    {
        $metrics = (new RetrievalEval)->metrics([['passage_rank' => 1], ['passage_rank' => 10], ['passage_rank' => null], ['rank' => 1], null]);

        $this->assertSame(
            ['recall_at_5' => '1/3 (33.3%)', 'recall_at_10' => '2/3 (66.7%)', 'recall_at_20' => '2/3 (66.7%)', 'mrr' => '0.367'],
            array_combine(array_map(fn (Metric $metric): string => $metric->name, $metrics), array_map(fn (Metric $metric): string => $metric->text(), $metrics)),
        );
        $this->assertSame(['-', '-', '-', '-'], array_map(fn (Metric $metric): string => $metric->text(), (new RetrievalEval)->metrics([])));
    }

    #[Test]
    public function the_text_of_a_passage_in_a_different_article_is_a_miss(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1], attributes: ['body' => 'Add your new card.']);

        $result = $this->runCase($this->case(['a-refused-payment'], passage: ['Add your new card.']));

        $this->assertFalse($result->score('hit_passage')?->passed);
        $this->assertSame([], $result->score('hit_passage')->output);
    }

    #[Test]
    #[TestWith(['Add your new card.'])]
    #[TestWith([[]])]
    #[TestWith([['']])]
    #[TestWith([[7]])]
    public function a_passage_that_is_not_a_list_of_texts_is_not_valid(mixed $passage): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('The case sara-how-to-pay has no list of texts in expected.passage.');

        RetrievalEval::passage(new EvalCase('sara-how-to-pay', 'edge', [], ['articles' => ['a-refused-payment'], 'passage' => $passage]));
    }

    #[Test]
    public function an_accepted_article_below_the_limit_is_a_miss_and_the_result_has_its_rank(): void
    {
        config(['support.articles.context.limit' => 1]);
        $this->article('a-refused-payment', [1, 0.1]);
        $this->article('pay-an-unpaid-trip', [1, 0.3]);

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertFalse($result->score('hit_at_k')?->passed);
        $this->assertSame(['a-refused-payment'], $result->score('hit_at_k')->output);
        $this->assertSame(2, $result->output->value['rank'] ?? null);
    }

    #[Test]
    public function a_question_that_two_articles_answer_is_a_hit_with_each_of_them(): void
    {
        $this->article('how-a-tariff-makes-a-fare', [1, 0.1]);
        $this->article('estimate-and-final-fare', [1, 0.2]);

        $result = $this->runCase($this->case(['estimate-and-final-fare', 'how-a-tariff-makes-a-fare']));

        $this->assertTrue($result->passed());
        $this->assertSame(1, $result->output->value['rank'] ?? null);
    }

    #[Test]
    public function a_question_that_accepts_no_article_passes_with_an_empty_block_and_scores_no_hit(): void
    {
        $this->article('pay-an-unpaid-trip', [0.1, 1]);

        $result = $this->runCase($this->case([], group: 'none'));

        $this->assertTrue($result->passed());
        $this->assertSame(['empty', 'readable'], $result->scores->pluck('name')->all());
        $this->assertSame([], $result->score('empty')?->output);
        $this->assertNull($result->output->value['rank'] ?? null);
        $this->assertSame(['pay-an-unpaid-trip'], array_column($result->output->value['ranking'] ?? [], 'slug'));
    }

    #[Test]
    public function a_question_that_accepts_no_article_fails_when_a_near_article_is_in_the_block(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.3]);
        $this->article('send-a-support-request', [0.1, 1]);

        $result = $this->runCase($this->case([], group: 'none'));

        $this->assertFalse($result->score('empty')?->passed);
        $this->assertSame(['pay-an-unpaid-trip'], $result->score('empty')->output);
        $this->assertNull($result->score('hit_at_k'));
    }

    #[Test]
    public function the_nearest_article_of_an_audience_that_the_app_cannot_read_is_never_in_the_block(): void
    {
        $this->article('unpaid-trip-policy', [1, 0.05], HelpArticleAudience::Admin);
        $this->article('pay-an-unpaid-trip', [1, 0.2]);

        $user = $this->runCase($this->case(['pay-an-unpaid-trip']));
        $admin = $this->runCase($this->case(['unpaid-trip-policy'], 'admin-panel'));

        $this->assertTrue($user->passed());
        $this->assertSame(['pay-an-unpaid-trip'], array_column($user->output->value['ranking'] ?? [], 'slug'));
        $this->assertTrue($admin->passed());
        $this->assertSame(['unpaid-trip-policy', 'pay-an-unpaid-trip'], array_column($admin->output->value['block'] ?? [], 'slug'));
    }

    /**
     * The retrieval is a fake here: the query does not return such a chunk (ADR 0047). The field finds the leak when the
     * query has an error.
     */
    #[Test]
    public function a_chunk_that_the_app_cannot_read_now_fails_the_field_readable_and_is_named(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        $oldAudience = $this->article('ask-for-a-refund', [1, 0.2]);
        $oldAudience->update(['audience' => HelpArticleAudience::Admin]);
        $oldChunk = $this->article('refund-policy', [1, 0.3], HelpArticleAudience::Admin);
        $oldChunk->update(['audience' => HelpArticleAudience::Rider]);
        $chunks = HelpArticleChunk::query()->with('article')->orderBy('id')->get()->map(fn (HelpArticleChunk $chunk): FoundHelpArticleChunkData => FoundHelpArticleChunkData::fromArray(['chunk' => $chunk, 'similarity' => 0.9]))->all();
        RetrieveHelpArticles::mock()->shouldReceive('forQuestion')->andReturn(RetrievedHelpArticlesData::fromArray(['chunks' => $chunks, 'not_fit' => 0, 'status' => RetrievalStatus::Completed]));

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertFalse($result->passed());
        $this->assertTrue($result->score('hit_at_1')?->passed);
        $this->assertSame(['ask-for-a-refund#0', 'refund-policy#0'], $result->score('readable')?->output);
    }

    #[Test]
    public function a_chunk_of_an_accepted_article_that_does_not_fit_the_maximum_of_the_block_is_a_miss(): void
    {
        $first = $this->article('a-refused-payment', [1, 0.1]);
        $this->article('pay-an-unpaid-trip', [1, 0.2], attributes: ['body' => str_repeat('Open the trip, and pay. ', 100)]);
        config(['support.articles.context.max_tokens' => $this->tokensOf($first)]);

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertFalse($result->score('hit_at_k')?->passed);
        $this->assertSame(1, $result->output->value['not_fit'] ?? null);
        $this->assertSame(2, $result->output->value['rank'] ?? null);
    }

    #[Test]
    public function the_result_keeps_the_block_with_its_similarities_its_tokens_and_the_ranking_with_no_minimum(): void
    {
        $first = $this->article('pay-an-unpaid-trip', [1, 0.1]);
        $second = $this->article('a-refused-payment', [1, 0.3]);
        $this->article('send-a-support-request', [0.2, 1]);

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertSame([
            'block' => [
                ['slug' => 'pay-an-unpaid-trip', 'position' => 0, 'similarity' => 0.995],
                ['slug' => 'a-refused-payment', 'position' => 0, 'similarity' => 0.958],
            ],
            'block_tokens' => $this->tokensOf($first, $second),
            'not_fit' => 0,
            'rank' => 1,
            'ranking' => [
                ['slug' => 'pay-an-unpaid-trip', 'similarity' => 0.995],
                ['slug' => 'a-refused-payment', 'similarity' => 0.958],
                ['slug' => 'send-a-support-request', 'similarity' => 0.196],
            ],
            'hit_at_1' => ['pay-an-unpaid-trip'],
            'hit_at_k' => ['pay-an-unpaid-trip', 'a-refused-payment'],
            'readable' => [],
        ], $result->output->value);
    }

    #[Test]
    public function the_input_tokens_are_the_tokens_of_one_embedding_of_the_question(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        EmbedTexts::mock()->shouldReceive('handle')->twice()->andReturn(EmbeddedTextsData::fromArray([
            'vectors' => [FakeVectors::vector([1, 0])],
            'model' => 'voyage-4',
            'dimensions' => 1024,
            'tokens' => 7,
            'cost_usd' => 0.00000042,
        ]));

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertSame([7, 0], [$result->output->inputTokens, $result->output->outputTokens]);
    }

    #[Test]
    public function a_failed_search_is_an_error_of_the_provider_and_not_a_miss(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1], attributes: ['body' => 'Your licence is a photo.']);
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertFalse($result->hasAnswer());
        $this->assertSame('The search is unavailable (AiProviderTimeoutException).', $result->output->error);
    }

    /**
     * An outage during a run must not change the score of the search with no sign.
     */
    #[Test]
    public function an_answer_of_the_keyword_search_is_an_error_and_not_a_score(): void
    {
        $this->article('pay-an-unpaid-trip', [1, 0.1], attributes: ['body' => 'Tap Pay to settle the trip.']);
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertFalse($result->hasAnswer());
        $this->assertSame('The embedding provider failed, and the keyword search answered. This is not a score of the search.', $result->output->error);
    }

    #[Test]
    #[TestWith(['support.articles.context.limit', 0])]
    #[TestWith(['support.articles.mode', 'tool'])]
    public function with_the_block_off_a_case_is_an_error_and_makes_no_request(string $key, int|string $value): void
    {
        config([$key => $value]);
        EmbedTexts::mock()->shouldNotReceive('handle');

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertSame('The block is off: support.articles.context.limit is 0, or support.articles.mode is tool.', $result->output->error);
    }

    #[Test]
    public function the_version_changes_with_each_setting_with_the_chunker_and_with_the_text_of_an_article_with_current_chunks(): void
    {
        $article = $this->article('pay-an-unpaid-trip', [1, 0.1]);
        $eval = new RetrievalEval;
        $versions = [$eval->instructionsVersion()];

        config(['support.articles.search.min_similarity' => 0.4]);
        $versions[] = $eval->instructionsVersion();
        config(['support.articles.context.limit' => 5]);
        $versions[] = $eval->instructionsVersion();
        config(['support.articles.context.max_tokens' => 3000]);
        $versions[] = $eval->instructionsVersion();
        config(['support.articles.chunks.max_tokens' => 200]);
        $versions[] = $eval->instructionsVersion();
        app()->bind(Chunker::class, fn (): FixedSizeChunker => new FixedSizeChunker(1000, 200));
        $versions[] = $eval->instructionsVersion();
        $article->forceFill(['content_hash' => hash('sha256', 'changed')])->save();
        $article->chunks()->update(['article_hash' => hash('sha256', 'changed'), 'chunker' => ChunkerVersion::current()]);
        $versions[] = $eval->instructionsVersion();
        config(['support.conversations.search_question.mode' => 'written']);
        $versions[] = $eval->instructionsVersion();
        config(['support.conversations.search_question.earlier_turns' => 1]);
        $versions[] = $eval->instructionsVersion();

        config(['support.articles.search.mode' => 'hybrid_all']);
        $versions[] = $eval->instructionsVersion();
        config(['support.articles.search.hybrid.keyword_weight' => 0.3]);
        $versions[] = $eval->instructionsVersion();

        $this->assertCount(11, array_unique($versions));
        $this->assertSame($versions[10], $eval->instructionsVersion(), 'The same settings give the same version.');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $versions[0]);
    }

    #[Test]
    public function the_eval_measures_the_embedding_model_of_the_configuration_only(): void
    {
        $eval = new RetrievalEval;

        $this->assertSame(ModelKind::Embedding, $eval->modelKind());
        $this->assertSame(EmbedTexts::model(), $eval->model(null));
        $this->assertSame(EmbedTexts::model(), $eval->model(EmbedTexts::model()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The chunks of the help articles have vectors of voyage-4, so the retrieval eval measures voyage-4 only.');

        $eval->model('voyage-4-lite');
    }

    #[Test]
    public function a_case_without_a_channel_of_oktopus_or_without_a_list_of_articles_is_not_valid(): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('The case sara-how-to-pay has no list of accepted articles in expected.articles.');

        try {
            $this->runCase($this->case([], 'web'));
            $this->fail('A case with an unknown channel ran.');
        } catch (DatasetNotValidException $exception) {
            $this->assertSame('The case sara-how-to-pay has no channel of Oktopus: user-app, driver-app, or admin-panel.', $exception->getMessage());
        }

        $this->runCase(new EvalCase('sara-how-to-pay', 'edge', ['channel' => 'user-app', 'question' => self::QUESTION], ['articles' => 'pay-an-unpaid-trip']));
    }

    private function runCase(EvalCase $case): CaseResult
    {
        return $this->app->make(EvalRunner::class)->runCase(new RetrievalEval, $case, (new RetrievalEval)->model(null));
    }

    #[Test]
    public function a_case_with_a_history_searches_with_the_search_question_and_stores_it(): void
    {
        config(['support.conversations.search_question.mode' => 'written']);
        SearchQuestionAgent::fake([['question' => self::QUESTION, 'needs_help_articles' => true]])->preventStrayPrompts();
        $this->article('pay-an-unpaid-trip', [1, 0.1]);

        $result = $this->runCase($this->followUp('And how?', ['pay-an-unpaid-trip']));

        $this->assertTrue($result->passed());
        $this->assertSame([self::QUESTION, 'written', true], array_slice(array_values($result->output->value['search_question'] ?? []), 0, 3));
    }

    #[Test]
    public function a_message_that_needs_no_article_passes_a_control_and_fails_a_case_that_accepts_an_article(): void
    {
        config(['support.conversations.search_question.mode' => 'written']);
        SearchQuestionAgent::fake(fn (): array => ['question' => self::QUESTION, 'needs_help_articles' => false]);
        $this->article('pay-an-unpaid-trip', [1, 0.1]);

        $this->assertTrue($this->runCase($this->followUp('Thank you.', []))->passed());
        $this->assertFalse($this->runCase($this->followUp('And how?', ['pay-an-unpaid-trip']))->passed());

        $withPassage = new EvalCase('follow-up', 'edge', ['channel' => 'user-app', 'question' => 'And how?', 'history' => [['question' => 'Is my trip unpaid?', 'answer' => 'Yes.']]], ['articles' => ['pay-an-unpaid-trip'], 'passage' => ['a']], 'A note.', 'follow_up');
        $this->assertNull($this->runCase($withPassage)->output->value['passage_rank'] ?? null);
    }

    #[Test]
    public function a_history_with_a_turn_that_has_no_answer_is_not_valid(): void
    {
        $this->expectException(DatasetNotValidException::class);

        RetrievalEval::history(new EvalCase('no-answer', 'edge', ['channel' => 'user-app', 'question' => 'And how?', 'history' => [['question' => 'Why?']]], ['articles' => []]));
    }

    /**
     * @param  list<string>  $accepted
     */
    private function followUp(string $question, array $accepted): EvalCase
    {
        return new EvalCase('follow-up', 'edge', ['channel' => 'user-app', 'question' => $question, 'history' => [['question' => 'Is my trip unpaid?', 'answer' => 'Yes.']]], ['articles' => $accepted], 'A note.', 'follow_up');
    }

    /**
     * The estimated tokens of a block with the first chunk of each of these articles.
     */
    private function tokensOf(HelpArticle ...$articles): int
    {
        return RetrieveHelpArticles::estimatedTokens(array_values(array_map(fn (HelpArticle $article): FoundHelpArticleChunkData => FoundHelpArticleChunkData::fromArray([
            'chunk' => $article->chunks()->with('article')->firstOrFail(),
            'similarity' => 0.0,
        ]), $articles)));
    }

    /**
     * @param  list<string>  $accepted
     * @param  list<string>  $passage
     */
    private function case(array $accepted, string $channel = 'user-app', string $group = 'answered', array $passage = []): EvalCase
    {
        return new EvalCase('sara-how-to-pay', 'edge', ['channel' => $channel, 'question' => self::QUESTION], $passage === [] ? ['articles' => $accepted] : ['articles' => $accepted, 'passage' => $passage], 'A note.', $group);
    }

    /**
     * @param  list<float|int>  $direction
     * @param  array<string, mixed>  $attributes
     */
    private function article(string $slug, array $direction, HelpArticleAudience $audience = HelpArticleAudience::Rider, array $attributes = []): HelpArticle
    {
        return HelpArticle::factory()->forAudience($audience)->withChunk(FakeVectors::vector($direction))->create(['slug' => $slug, ...$attributes]);
    }

    #[Test]
    public function with_the_reranker_the_block_has_its_order_its_scores_and_its_tokens_and_the_ranking_is_the_first_stage(): void
    {
        config(['support.articles.rerank.enabled' => true]);
        $this->article('a-refused-payment', [1, 0.1]);
        $this->article('pay-an-unpaid-trip', [1, 0.3]);
        HelpArticle::query()->where('slug', 'a-refused-payment')->update(['title' => 'Refused']);
        HelpArticle::query()->where('slug', 'pay-an-unpaid-trip')->update(['title' => 'Unpaid']);
        FakeScores::fake(['Refused' => 0.6, 'Unpaid' => 0.9]);

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertTrue($result->score('hit_at_1')?->passed);
        $this->assertSame([0.9, 0.6], array_column($result->output->value['block'] ?? [], 'score'));
        $this->assertSame(2, $result->output->value['rank'] ?? null);
    }

    #[Test]
    public function a_failed_reranker_is_an_error_of_the_case_and_not_a_score(): void
    {
        config(['support.articles.rerank.enabled' => true]);
        $this->article('a-refused-payment', [1, 0.1]);
        $this->article('pay-an-unpaid-trip', [1, 0.3]);
        Reranking::fake(fn () => throw RateLimitedException::forProvider('voyageai'));

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertStringStartsWith('The reranker failed', (string) $result->output->error);
    }

    #[Test]
    public function with_the_sub_question_step_on_the_case_stores_the_parts_and_the_version_has_its_settings(): void
    {
        $eval = new RetrievalEval;
        $versions = [$eval->instructionsVersion()];
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        $off = $this->runCase($this->case(['pay-an-unpaid-trip']));

        config(['support.articles.sub_questions.enabled' => true, 'support.articles.sub_questions.only_with_signs' => false, 'support.articles.sub_questions.limit' => 4]);
        FakeVectors::fake(['how do i pay it?' => [1, 0], 'can i pay in cash?' => [0, 1]]);
        SubQuestionAgent::fake([['questions' => [self::QUESTION, 'Can I pay in cash?']]]);
        $on = $this->runCase($this->case(['pay-an-unpaid-trip']));
        $versions[] = $eval->instructionsVersion();
        config(['support.articles.sub_questions.limit' => 6]);
        $versions[] = $eval->instructionsVersion();
        config(['support.articles.sub_questions.only_with_signs' => true]);
        $versions[] = $eval->instructionsVersion();

        $this->assertArrayNotHasKey('parts', $off->output->value ?? []);
        $this->assertSame([[self::QUESTION, 'Can I pay in cash?'], false], [$on->output->value['parts'] ?? null, $on->output->value['division_failed'] ?? null]);
        $this->assertTrue($on->score('hit_at_1')?->passed);
        $this->assertCount(4, array_unique($versions));
    }

    #[Test]
    public function a_failed_division_is_an_error_of_the_case_and_not_a_score(): void
    {
        config(['support.articles.sub_questions.enabled' => true, 'support.articles.sub_questions.only_with_signs' => false]);
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        SubQuestionAgent::fake([['questions' => []]]);

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertStringStartsWith('The small model failed to divide the message.', (string) $result->output->error);
    }

    #[Test]
    public function with_hyde_on_the_block_uses_the_hypothetical_answer_and_the_case_stores_it(): void
    {
        $eval = new RetrievalEval;
        $versions = [$eval->instructionsVersion()];
        $this->article('pay-an-unpaid-trip', [0, 1]);
        $off = $this->runCase($this->case(['pay-an-unpaid-trip']));

        config(['support.articles.hyde.mode' => 'replace']);
        FakeVectors::fake([SearchHelpArticles::normalize(self::QUESTION) => [1, 0], 'Open the trip and pay.' => [0, 1]]);
        HypotheticalAnswerAgent::fake(['Open the trip and pay.']);
        $on = $this->runCase($this->case(['pay-an-unpaid-trip']));
        $versions[] = $eval->instructionsVersion();
        config(['support.articles.hyde.mode' => 'add']);
        $versions[] = $eval->instructionsVersion();

        $this->assertArrayNotHasKey('hypothetical_answer', $off->output->value ?? []);
        $this->assertFalse($off->score('hit_at_k')?->passed);
        $this->assertTrue($on->score('hit_at_k')?->passed);
        $this->assertSame(['Open the trip and pay.', false], [$on->output->value['hypothetical_answer'] ?? null, $on->output->value['hypothetical_answer_failed'] ?? null]);
        $this->assertCount(3, array_unique($versions));
    }

    #[Test]
    public function a_failed_hypothetical_answer_is_an_error_of_the_case_and_not_a_score(): void
    {
        config(['support.articles.hyde.mode' => 'replace']);
        $this->article('pay-an-unpaid-trip', [1, 0.1]);
        HypotheticalAnswerAgent::fake(['']);

        $result = $this->runCase($this->case(['pay-an-unpaid-trip']));

        $this->assertStringStartsWith('The small model failed to write the hypothetical answer.', (string) $result->output->error);
    }

    /**
     * The two failures of a search with two stages: the reranker removed the chunk, or the first stage did not find it.
     */
    #[Test]
    public function hit_candidates_tells_a_chunk_that_the_reranker_removed_from_a_chunk_that_was_not_a_candidate(): void
    {
        config(['support.articles.rerank.enabled' => true, 'support.articles.rerank.candidates' => 2]);
        $this->article('a-refused-payment', [1, 0.1]);
        $this->article('pay-an-unpaid-trip', [1, 0.3]);
        $this->article('payment-methods', [1, 0.5]);
        HelpArticle::query()->each(fn (HelpArticle $article) => $article->update(['title' => $article->slug]));
        FakeScores::fake(['a-refused-payment' => 0.9, 'pay-an-unpaid-trip' => 0.2, 'payment-methods' => 0.9]);

        $removed = $this->runCase($this->case(['pay-an-unpaid-trip']));
        $notCandidate = $this->runCase($this->case(['payment-methods']));

        $this->assertSame([false, true], [$removed->score('hit_at_k')?->passed, $removed->score('hit_candidates')?->passed]);
        $this->assertSame(2, $removed->output->value['candidate_rank'] ?? null);
        $this->assertSame([false, false], [$notCandidate->score('hit_at_k')?->passed, $notCandidate->score('hit_candidates')?->passed]);
        $this->assertNull($notCandidate->output->value['candidate_rank'] ?? null);
    }

    #[Test]
    public function with_parent_text_on_the_block_has_the_two_parts_and_the_run_marks_the_text_that_no_search_found(): void
    {
        config(['support.articles.context.limit' => 1, 'support.articles.parent.mode' => 'none']);
        $eval = new RetrievalEval;
        $article = $this->article('apply-to-drive', [0, 1], attributes: ['body' => 'An admin checks it.']);
        HelpArticleChunk::factory()->for($article, 'article')->at(1, 'You get an email.')->withVector(FakeVectors::vector([1, 0.1]))->create();
        $case = $this->withParts([
            ['question' => 'What occurs in the review?', 'articles' => ['apply-to-drive'], 'passage' => ['An admin checks it.']],
            ['question' => 'What occurs after the decision?', 'articles' => ['apply-to-drive'], 'passage' => ['You get an email.']],
        ]);
        $versions = [$eval->instructionsVersion()];
        $none = $this->runCase($case);

        config(['support.articles.parent.mode' => 'neighbours']);
        $versions[] = $eval->instructionsVersion();
        $neighbours = $this->runCase($case);

        $this->assertSame([false, true], [$none->score('hit_parts')?->passed, $neighbours->score('hit_parts')?->passed]);
        $this->assertSame(['slug' => 'apply-to-drive', 'position' => 0, 'parent_text' => true], $neighbours->output->value['block'][1] ?? null);
        $this->assertNotSame($versions[0], $versions[1]);
    }

    #[Test]
    public function the_settings_of_the_reranker_are_in_the_version_only_when_it_is_on(): void
    {
        $eval = new RetrievalEval;
        $off = $eval->instructionsVersion();
        config(['support.articles.rerank.min_score' => 0.45]);
        $this->assertSame($off, $eval->instructionsVersion());

        config(['support.articles.rerank.enabled' => true]);
        $on = $eval->instructionsVersion();
        config(['support.articles.rerank.min_score' => 0.5]);

        $this->assertCount(3, array_unique([$off, $on, $eval->instructionsVersion()]));
    }
}
