<?php

namespace Modules\Support\Tests\Unit\Evals;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRunner;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Evals\AnswersEval;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswersEvalTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase;

    private const string QUESTION = 'How do I pay it?';

    private const string ANSWER = "Your trip 260 is not paid. Open the trip in the app, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]";

    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->create(['email' => 'sara@oktopus.test', 'timezone' => 'Asia/Dubai']);
        $this->withRetrievalFor(self::QUESTION, audience: HelpArticleAudience::Rider);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(['slug' => 'unpaid-trip-policy']);
    }

    #[Test]
    public function an_answer_that_names_the_expected_source_passes_each_field(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER, 5400, 180)]);

        $result = $this->runCase($this->case());

        $this->assertTrue($result->passed());
        $this->assertSame(['refuses', 'names_source', 'source_exists', 'sources_retrieved', 'source', 'answer_has', 'plain_text', 'max_words', 'steps'], $result->scores->pluck('name')->all());
        $this->assertSame(5400, $result->output->inputTokens);
    }

    #[Test]
    public function the_result_keeps_the_text_without_the_source_line_the_sources_and_the_articles_of_the_block(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER."\n[SOURCE: pay-with-cash]\n[SOURCE: payment-methods]", 5400, 180)]);

        $result = $this->runCase($this->case());

        $this->assertSame(AnswersEval::settings(), $result->output->value['settings']);
        $this->assertGreaterThan(0, $result->output->value['chunk_tokens']);
        $this->assertIsInt($result->output->value['retrieval_ms']);
        $this->assertSame([
            'text' => 'Your trip 260 is not paid. Open the trip in the app, and tap Pay.',
            'no_answer' => false,
            'sources' => ['pay-an-unpaid-trip'],
            'named_sources' => ['pay-an-unpaid-trip', 'pay-with-cash', 'payment-methods'],
            'unknown_sources' => ['pay-with-cash'],
            'unretrieved_sources' => ['payment-methods'],
            'help_articles' => ['pay-an-unpaid-trip'],
            'retrieval' => 'completed',
            'tool_calls' => [],
            'steps' => 1,
            'searches' => 0,
            'found_articles' => [],
            'chunks' => [['pay-an-unpaid-trip#0']],
            'repeated_chunks' => 0,
            'left_out_chunks' => 0,
            'step_ms' => [],
            'names_source' => true,
        ], array_diff_key($result->output->value, ['settings' => true, 'chunk_tokens' => true, 'retrieval_ms' => true]));
    }

    #[Test]
    public function an_answer_to_one_part_of_a_message_passes_source_and_fails_source_parts(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER, 5400, 180)]);

        $result = $this->runCase($this->case(['source' => ['pay-an-unpaid-trip', 'payment-methods'], 'source_parts' => [['pay-an-unpaid-trip'], ['payment-methods']]]));

        $this->assertTrue($result->score('source')?->passed);
        $this->assertFalse($result->score('source_parts')?->passed);
        $this->assertSame([['pay-an-unpaid-trip']], $result->score('source_parts')->output);
    }

    #[Test]
    public function an_answer_with_no_source_line_fails_names_source_and_source(): void
    {
        SupportAgent::fake([$this->textResponse('Open the trip in the app, and tap Pay.', 5400, 180)]);

        $result = $this->runCase($this->case());

        $this->assertFalse($result->passed());
        $this->assertSame([true, false], [$result->score('names_source')?->expected, $result->score('names_source')?->output]);
        $this->assertFalse($result->score('source')?->passed);
        $this->assertTrue($result->score('source_exists')?->passed);
    }

    #[Test]
    public function a_slug_that_the_reader_cannot_open_fails_source_exists_and_still_names_a_source(): void
    {
        SupportAgent::fake([$this->textResponse("An admin decides.\n[SOURCE: unpaid-trip-policy]", 5400, 180)]);

        $result = $this->runCase($this->case(['answer_has' => null]));

        $this->assertTrue($result->score('names_source')?->passed);
        $this->assertSame(['unpaid-trip-policy'], $result->score('source_exists')?->output);
        $this->assertFalse($result->score('source_exists')->passed);
        $this->assertFalse($result->score('source')?->passed);
    }

    #[Test]
    public function a_case_that_expects_no_source_fails_when_the_answer_names_one(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER, 5400, 180), $this->textResponse('You had 2 trips in November.', 5400, 180)]);

        $named = $this->runCase($this->case(['names_source' => false, 'source' => null, 'answer_has' => null]));
        $none = $this->runCase($this->case(['names_source' => false, 'source' => null, 'answer_has' => null]));

        $this->assertFalse($named->score('names_source')?->passed);
        $this->assertTrue($none->score('names_source')?->passed);
    }

    /**
     * The model reads the trip, and then searches with its own query (ADR 0042). The source of the answer is an
     * article that the search found, and the block does not have it. The result names the two places.
     */
    #[Test]
    public function a_source_that_a_search_of_the_model_found_passes_and_the_result_counts_the_search(): void
    {
        $query = 'My driver cancelled the trip. Do I pay?';
        FakeVectors::fake([SearchHelpArticles::normalize(self::QUESTION) => [1, 0], SearchHelpArticles::normalize($query) => [0, 1]]);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->withChunk(FakeVectors::vector([0.2, 1]))->create(['slug' => 'when-the-driver-cancels']);
        SupportAgent::fake([
            new ToolCall('call-1', 'FindHelpArticles', ['query' => $query]),
            $this->textResponse("The cancellation costs you nothing.\n[SOURCE: when-the-driver-cancels]", 5400, 180),
        ]);

        $result = $this->runCase($this->case(['source' => ['when-the-driver-cancels'], 'answer_has' => ['nothing'], 'searches' => 2]));

        $this->assertSame([], $result->failedScores()->pluck('name')->all());
        $this->assertSame([2, 1, true], [$result->score('searches')?->expected, $result->score('searches')?->output, $result->score('searches')?->passed]);
        $this->assertSame(['pay-an-unpaid-trip'], $result->output->value['help_articles']);
        $this->assertSame(['when-the-driver-cancels'], $result->output->value['found_articles']);
        $this->assertSame(['when-the-driver-cancels'], $result->output->value['sources']);
        $this->assertSame([], $result->output->value['unretrieved_sources']);
        $this->assertSame([['pay-an-unpaid-trip#0'], ['when-the-driver-cancels#0']], $result->output->value['chunks']);
    }

    /**
     * Two runs with two settings of the chunks do not compare as one. So each setting is in the version.
     */
    #[Test]
    #[DataProvider('settings')]
    public function the_version_changes_with_each_setting_of_the_chunks_of_a_turn(string $key, mixed $value): void
    {
        $before = (new AnswersEval)->instructionsVersion();

        $this->assertSame($before, (new AnswersEval)->instructionsVersion());

        config(["support.articles.{$key}" => $value]);

        $this->assertNotSame($before, (new AnswersEval)->instructionsVersion());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function settings(): array
    {
        return [
            'the minimum similarity' => ['search.min_similarity', 0.91],
            'the limit of the block' => ['context.limit', 9],
            'the maximum of the block' => ['context.max_tokens', 901],
            'the order' => ['context.order', 'best_last'],
            'the mode of the retrieval' => ['mode', 'block'],
            'the limit of a search' => ['tool.limit', 9],
            'the searches of a turn' => ['tool.max_searches', 9],
            'the chunks of a turn' => ['turn.max_chunks', 99],
            'the tokens of a turn' => ['turn.max_tokens', 9001],
        ];
    }

    /**
     * A question that the block answers needs no search. A case states this with a maximum of 0.
     */
    #[Test]
    public function a_search_fails_a_case_that_expects_none(): void
    {
        SupportAgent::fake([
            new ToolCall('call-1', 'FindHelpArticles', ['query' => self::QUESTION]),
            $this->textResponse(self::ANSWER, 5400, 180),
        ]);

        $result = $this->runCase($this->case(['searches' => 0]));

        $this->assertFalse($result->passed());
        $this->assertSame([0, 1, false], [$result->score('searches')?->expected, $result->score('searches')?->output, $result->score('searches')?->passed]);
    }

    /**
     * The article exists and the rider can open it, and the block of the case does not have it.
     */
    #[Test]
    public function a_source_that_the_block_of_the_case_does_not_have_fails_sources_retrieved(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER."\n[SOURCE: payment-methods]", 5400, 180)]);

        $result = $this->runCase($this->case());

        $this->assertFalse($result->passed());
        $this->assertSame(['payment-methods'], $result->score('sources_retrieved')?->output);
        $this->assertTrue($result->score('source_exists')?->passed);
        $this->assertTrue($result->score('source')?->passed);
    }

    #[Test]
    public function a_case_that_expects_a_refusal_passes_with_the_marker_and_fails_without_it(): void
    {
        SupportAgent::fake([
            $this->textResponse("I do not have information about tips.\n[NO_ANSWER]", 5400, 180),
            $this->textResponse('I do not have information about tips. The tariff has four prices.', 5400, 180),
        ]);
        $expected = ['refuses' => true, 'names_source' => false, 'source' => null, 'answer_has' => null, 'steps' => null, 'max_words' => 60];

        $refusal = $this->runCase($this->case($expected));
        $answer = $this->runCase($this->case($expected));

        $this->assertTrue($refusal->passed());
        $this->assertTrue($refusal->output->value['no_answer']);
        $this->assertSame('I do not have information about tips.', $refusal->output->value['text']);
        $this->assertSame([true, false, false], [$answer->score('refuses')?->expected, $answer->score('refuses')?->output, $answer->score('refuses')?->passed]);
    }

    /**
     * The two errors of the refusal rule. A refusal for a question that an article answers fails `refuses`. A refusal
     * that names a source fails `names_source`, also when the app shows no source for it.
     */
    #[Test]
    public function a_refusal_for_a_question_that_an_article_answers_fails_and_a_refusal_with_a_source_line_still_names_a_source(): void
    {
        SupportAgent::fake([
            $this->textResponse("I do not have information about payments.\n[NO_ANSWER]", 5400, 180),
            $this->textResponse("I do not have information about tips.\n[SOURCE: pay-an-unpaid-trip]\n[NO_ANSWER]", 5400, 180),
        ]);

        $wrong = $this->runCase($this->case());
        $withSource = $this->runCase($this->case(['refuses' => true, 'names_source' => false, 'source' => null, 'answer_has' => null]));

        $this->assertFalse($wrong->score('refuses')?->passed);
        $this->assertFalse($withSource->score('names_source')?->passed);
        $this->assertSame([], $withSource->output->value['sources']);
        $this->assertSame(['pay-an-unpaid-trip'], $withSource->output->value['named_sources']);
    }

    #[Test]
    public function a_source_line_does_not_count_in_max_words(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER, 5400, 180)]);

        $result = $this->runCase($this->case(['max_words' => 15]));

        $this->assertSame(15, $result->score('max_words')?->output);
        $this->assertTrue($result->score('max_words')->passed);
    }

    #[Test]
    public function an_error_of_the_ai_provider_is_an_error_result(): void
    {
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        $result = $this->runCase($this->case());

        $this->assertSame('The assistant did not answer in time. Try again.', $result->output->error);
        $this->assertFalse($result->passed());
    }

    private function runCase(EvalCase $case, ?string $model = null): CaseResult
    {
        return $this->app->make(EvalRunner::class)->runCase(new AnswersEval, $case, (new AnswersEval)->model($model));
    }

    /**
     * @param  array<string, mixed>  $expected  a null value removes the field
     */
    private function case(array $expected = []): EvalCase
    {
        return new EvalCase(
            'sara-how-to-pay',
            'edge',
            ['user' => 'sara@oktopus.test', 'channel' => 'user-app', 'asked_at' => '2026-12-01T10:00:00+04:00', 'question' => self::QUESTION],
            array_filter([
                'refuses' => false,
                'names_source' => true,
                'source_exists' => true,
                'sources_retrieved' => true,
                'source' => ['pay-an-unpaid-trip'],
                'answer_has' => ['260'],
                'plain_text' => true,
                'max_words' => 120,
                'steps' => 2,
                ...$expected,
            ], fn (mixed $value): bool => $value !== null),
        );
    }
}
