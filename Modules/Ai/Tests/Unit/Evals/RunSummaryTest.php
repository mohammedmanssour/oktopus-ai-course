<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\Check;
use Modules\Ai\Evals\RunSummary;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RunSummaryTest extends TestCase
{
    #[Test]
    public function the_score_of_the_run_is_the_share_of_the_scored_cases_with_each_check_correct(): void
    {
        $summary = new RunSummary(['category', 'priority'], [
            CaseResult::scored('a', ['category' => 'fare'], [Check::equal('category', 'fare', 'fare'), Check::equal('priority', 'normal', 'normal')], 2300, 100),
            CaseResult::scored('b', ['category' => 'fare'], [Check::equal('category', 'payment', 'payment'), Check::equal('priority', 'high', 'normal')], 2300, 120),
            CaseResult::scored('c', ['category' => 'fare'], [Check::equal('category', 'other', 'other')], 2300, 80),
            CaseResult::notValid('d', 'not_valid (summary)', 2300, 300),
            CaseResult::error('e', 'The assistant is unavailable. Try again later.'),
        ]);

        $this->assertSame(5, $summary->cases());
        $this->assertSame(4, $summary->scored());
        $this->assertSame(2, $summary->passed());
        $this->assertSame(1, $summary->notValid());
        $this->assertSame(1, $summary->errors());
        $this->assertSame(0.5, $summary->score());
    }

    #[Test]
    public function the_score_of_a_field_counts_the_answers_that_score_it(): void
    {
        $summary = new RunSummary(['category', 'priority'], [
            CaseResult::scored('a', ['category' => 'fare'], [Check::equal('category', 'fare', 'fare'), Check::equal('priority', 'normal', 'normal')], 0, 0),
            CaseResult::scored('b', ['category' => 'fare'], [Check::equal('category', 'payment', 'payment'), Check::equal('priority', 'high', 'normal')], 0, 0),
            CaseResult::scored('c', ['category' => 'fare'], [Check::equal('category', 'other', 'fare')], 0, 0),
            CaseResult::notValid('d', 'cut', 0, 0),
        ]);

        $this->assertSame([
            'category' => ['correct' => 2, 'scored' => 3],
            'priority' => ['correct' => 1, 'scored' => 2],
        ], $summary->fieldScores());
    }

    #[Test]
    public function the_tokens_are_the_sum_of_each_answer_also_an_answer_that_is_not_valid(): void
    {
        $summary = new RunSummary(['category'], [
            CaseResult::scored('a', ['category' => 'fare'], [Check::equal('category', 'fare', 'fare')], 2300, 100),
            CaseResult::notValid('b', 'cut', 2400, 1500),
            CaseResult::error('c', 'cURL error 28'),
        ]);

        $this->assertSame(4700, $summary->inputTokens());
        $this->assertSame(1600, $summary->outputTokens());
    }

    #[Test]
    public function the_cost_of_the_run_is_the_sum_of_the_cost_of_each_case(): void
    {
        $summary = new RunSummary(['category'], [
            CaseResult::scored('a', ['category' => 'fare'], [Check::equal('category', 'fare', 'fare')], 2300, 100)->withCost(0.0056),
            CaseResult::notValid('b', 'cut', 2400, 1500)->withCost(0.0198),
            CaseResult::error('c', 'cURL error 28'),
        ]);

        $this->assertEqualsWithDelta(0.0254, $summary->costUsd(), 0.0000001);
    }

    #[Test]
    public function without_a_scored_case_the_run_has_no_score(): void
    {
        $summary = new RunSummary(['category'], [CaseResult::error('a', 'cURL error 28')]);

        $this->assertNull($summary->score());
        $this->assertSame(['category' => ['correct' => 0, 'scored' => 0]], $summary->fieldScores());
    }

    #[Test]
    public function a_case_passes_only_when_the_app_accepted_the_answer_and_each_check_is_correct(): void
    {
        $this->assertTrue(CaseResult::scored('a', ['category' => 'fare'], [Check::equal('category', 'fare', 'fare')], 0, 0)->passed());
        $this->assertTrue(CaseResult::scored('a', ['category' => 'fare'], [], 0, 0)->passed());
        $this->assertFalse(CaseResult::scored('a', ['category' => 'fare'], [Check::equal('category', 'fare', 'refund')], 0, 0)->passed());
        $this->assertFalse(CaseResult::notValid('a', 'cut', 0, 0)->passed());
        $this->assertFalse(CaseResult::error('a', 'cURL error 28')->passed());
    }

    #[Test]
    public function the_values_of_a_list_compare_in_any_order_and_a_repeated_value_counts(): void
    {
        $this->assertTrue(Check::sameValues('amounts', [9040, 10090], [10090, 9040])->passed);
        $this->assertTrue(Check::sameValues('amounts', [], [])->passed);
        $this->assertFalse(Check::sameValues('amounts', [4830], [4830, 4830])->passed);
        $this->assertFalse(Check::sameValues('amounts', [9040], [])->passed);
    }

    #[Test]
    public function the_summary_of_some_cases_has_their_results_only_with_the_same_fields(): void
    {
        $summary = new RunSummary(['category', 'priority'], [
            CaseResult::scored('a', [], [Check::equal('category', 'fare', 'fare')], 10, 0),
            CaseResult::scored('b', [], [Check::equal('category', 'fare', 'other')], 20, 0),
            CaseResult::error('c', 'The assistant is unavailable. Try again later.'),
        ]);

        $only = $summary->only(['b', 'c']);

        $this->assertSame(2, $only->cases());
        $this->assertSame(1, $only->scored());
        $this->assertSame(0, $only->passed());
        $this->assertSame(20, $only->inputTokens());
        $this->assertSame(['category' => ['correct' => 0, 'scored' => 1], 'priority' => ['correct' => 0, 'scored' => 0]], $only->fieldScores());
    }

    #[Test]
    public function two_values_are_equal_only_with_the_same_type(): void
    {
        $this->assertTrue(Check::equal('is_safety_report', false, false)->passed);
        $this->assertFalse(Check::equal('is_safety_report', false, 'false')->passed);
        $this->assertFalse(Check::equal('priority', 'high', 'normal')->passed);
    }
}
