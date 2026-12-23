<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\FieldScore;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\RunSummary;
use Modules\Ai\Evals\Scorer;
use Modules\Ai\Evals\Scorers\ExactMatch;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RunSummaryTest extends TestCase
{
    #[Test]
    public function the_score_of_the_run_is_the_share_of_the_cases_with_an_answer_with_each_score_correct(): void
    {
        $summary = new RunSummary($this->scorers(), [
            $this->accepted(['category' => 'fare', 'priority' => 'normal'], ['category' => 'fare', 'priority' => 'normal'], 2300, 100),
            $this->accepted(['category' => 'payment', 'priority' => 'high'], ['category' => 'payment', 'priority' => 'normal'], 2300, 120),
            $this->accepted(['category' => 'other'], ['category' => 'other'], 2300, 80),
            new CaseResult($this->evalCase(), Output::notValid('not_valid (summary)', 2300, 300)),
            new CaseResult($this->evalCase(), Output::error('The assistant is unavailable. Try again later.')),
        ]);

        $this->assertSame(5, $summary->cases());
        $this->assertSame(4, $summary->answered());
        $this->assertSame(2, $summary->passed());
        $this->assertSame(1, $summary->notValid());
        $this->assertSame(1, $summary->errors());
        $this->assertSame(0.5, $summary->score());
    }

    #[Test]
    public function the_score_of_a_field_counts_the_answers_that_score_it(): void
    {
        $summary = new RunSummary($this->scorers(), [
            $this->accepted(['category' => 'fare', 'priority' => 'normal'], ['category' => 'fare', 'priority' => 'normal']),
            $this->accepted(['category' => 'payment', 'priority' => 'high'], ['category' => 'payment', 'priority' => 'normal']),
            $this->accepted(['category' => 'other'], ['category' => 'fare']),
            new CaseResult($this->evalCase(), Output::notValid('cut', 0, 0)),
        ]);

        $this->assertEquals([
            new FieldScore('category', 2, 3),
            new FieldScore('priority', 1, 2),
        ], $summary->fieldScores()->all());
        $this->assertSame(0.5, $summary->fieldScores()[1]->share());
    }

    #[Test]
    public function the_tokens_are_the_sum_of_each_answer_also_an_answer_that_is_not_valid(): void
    {
        $summary = new RunSummary($this->scorers(), [
            $this->accepted(['category' => 'fare'], ['category' => 'fare'], 2300, 100),
            new CaseResult($this->evalCase(), Output::notValid('cut', 2400, 1500)),
            new CaseResult($this->evalCase(), Output::error('cURL error 28')),
        ]);

        $this->assertSame(4700, $summary->inputTokens());
        $this->assertSame(1600, $summary->outputTokens());
    }

    #[Test]
    public function the_cost_of_the_run_is_the_sum_of_the_cost_of_each_case(): void
    {
        $summary = new RunSummary($this->scorers(), [
            new CaseResult($this->evalCase(), Output::of(['category' => 'fare'], 2300, 100), costUsd: 0.0056),
            new CaseResult($this->evalCase(), Output::notValid('cut', 2400, 1500), costUsd: 0.0198),
            new CaseResult($this->evalCase(), Output::error('cURL error 28')),
        ]);

        $this->assertEqualsWithDelta(0.0254, $summary->costUsd(), 0.0000001);
    }

    #[Test]
    public function without_a_case_with_an_answer_the_run_has_no_score(): void
    {
        $summary = new RunSummary([ExactMatch::field('category')], [new CaseResult($this->evalCase(), Output::error('cURL error 28'))]);

        $this->assertNull($summary->score());
        $this->assertEquals([new FieldScore('category', 0, 0)], $summary->fieldScores()->all());
        $this->assertNull($summary->fieldScores()[0]->share());
    }

    #[Test]
    public function a_case_passes_only_when_the_app_accepted_the_answer_and_each_score_is_correct(): void
    {
        $this->assertTrue($this->accepted(['category' => 'fare'], ['category' => 'fare'])->passed());
        $this->assertTrue($this->accepted([], [])->passed());
        $this->assertFalse($this->accepted(['category' => 'fare'], ['category' => 'refund'])->passed());
        $this->assertFalse((new CaseResult($this->evalCase(), Output::notValid('cut', 0, 0)))->passed());
        $this->assertFalse((new CaseResult($this->evalCase(), Output::error('cURL error 28')))->passed());
    }

    #[Test]
    public function the_summary_of_some_cases_has_their_results_only_with_the_same_scorers(): void
    {
        $summary = new RunSummary($this->scorers(), [
            $this->accepted(['category' => 'fare'], ['category' => 'fare'], 10, 0, 'a'),
            $this->accepted(['category' => 'fare'], ['category' => 'other'], 20, 0, 'b'),
            new CaseResult($this->evalCase([], 'c'), Output::error('The assistant is unavailable. Try again later.')),
        ]);

        $only = $summary->only(['b', 'c']);

        $this->assertSame(2, $only->cases());
        $this->assertSame(1, $only->answered());
        $this->assertSame(0, $only->passed());
        $this->assertSame(20, $only->inputTokens());
        $this->assertEquals([new FieldScore('category', 0, 1), new FieldScore('priority', 0, 0)], $only->fieldScores()->all());
    }

    /**
     * @return list<Scorer>
     */
    private function scorers(): array
    {
        return [ExactMatch::field('category'), ExactMatch::field('priority')];
    }

    /**
     * The result of an accepted output, with the scores of the two scorers.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $value
     */
    private function accepted(array $expected, array $value, int $inputTokens = 0, int $outputTokens = 0, string $id = 'a'): CaseResult
    {
        return new CaseResult(
            $this->evalCase($expected, $id),
            Output::of($value, $inputTokens, $outputTokens),
            array_filter(array_map(fn (Scorer $scorer) => $scorer->score($value, $expected), $this->scorers())),
        );
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function evalCase(array $expected = [], string $id = 'a'): EvalCase
    {
        return new EvalCase($id, 'demo', [], $expected);
    }
}
