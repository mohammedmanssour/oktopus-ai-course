<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Modules\Ai\Enums\CaseStatus;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRunner;
use Modules\Ai\Support\Pricing;
use Modules\Ai\Tests\Support\FixedOutputEval;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The runner runs an eval whose task gives a fixed output for each case, so no test makes a request to the AI
 * provider.
 */
class EvalRunnerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = (string) tempnam(sys_get_temp_dir(), 'dataset');

        file_put_contents($this->file, (string) json_encode(['cases' => [
            ['id' => 'a', 'source' => 'demo', 'input' => ['text' => 'A'], 'expected' => ['priority' => 'high', 'amounts' => [500, 1200]]],
            ['id' => 'b', 'source' => 'demo', 'input' => ['text' => 'B'], 'expected' => ['priority' => 'normal']],
            ['id' => 'c', 'source' => 'edge', 'input' => ['text' => 'C'], 'expected' => ['priority' => 'low']],
            ['id' => 'd', 'source' => 'edge', 'input' => ['text' => 'D'], 'expected' => ['priority' => 'low']],
        ]]));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    #[Test]
    public function it_gives_one_result_for_each_case_in_the_sequence_of_the_dataset(): void
    {
        $run = $this->runner()->prepare($this->eval())->run();

        $this->assertSame(['a', 'b', 'c', 'd'], $run->results->map(fn (CaseResult $result): string => $result->case->id)->all());
        $this->assertSame($run->results[1], $run->result('b'));
        $this->assertNull($run->result('z'));
        $this->assertGreaterThanOrEqual(0, $run->durationMs);
    }

    #[Test]
    public function each_scorer_scores_an_accepted_output_and_a_field_without_an_expected_value_has_no_score(): void
    {
        $run = $this->runner()->prepare($this->eval())->run();

        $a = $run->result('a');
        $this->assertNotNull($a);
        $this->assertSame(['priority', 'amounts'], $a->scores->pluck('name')->all());
        $this->assertFalse($a->passed());
        $this->assertSame('priority', $a->failedScores()->sole()->name);
        $this->assertSame('high', $a->failedScores()->sole()->expected);
        $this->assertSame('normal', $a->failedScores()->sole()->output);
        $this->assertTrue($a->score('amounts')?->passed);

        $b = $run->result('b');
        $this->assertNotNull($b);
        $this->assertSame(['priority'], $b->scores->pluck('name')->all());
        $this->assertTrue($b->passed());
    }

    #[Test]
    public function an_output_that_is_not_valid_and_an_error_have_no_score(): void
    {
        $run = $this->runner()->prepare($this->eval())->run();

        $notValid = $run->result('c');
        $this->assertNotNull($notValid);
        $this->assertSame(CaseStatus::NotValid, $notValid->status());
        $this->assertTrue($notValid->scores->isEmpty());

        $error = $run->result('d');
        $this->assertNotNull($error);
        $this->assertSame(CaseStatus::Error, $error->status());
        $this->assertTrue($error->scores->isEmpty());
    }

    #[Test]
    public function the_summary_of_the_run_counts_the_results_with_the_scorers_of_the_eval(): void
    {
        $summary = $this->runner()->prepare($this->eval())->run()->summary();

        $this->assertSame(4, $summary->cases());
        $this->assertSame(3, $summary->answered());
        $this->assertSame(1, $summary->passed());
        $this->assertSame(1, $summary->notValid());
        $this->assertSame(1, $summary->errors());
        $this->assertSame(['priority', 'amounts'], $summary->fieldScores()->pluck('field')->all());
        $this->assertSame(1, $summary->fieldScores()[0]->correct);
        $this->assertSame(2, $summary->fieldScores()[0]->scored);
    }

    #[Test]
    public function the_limit_runs_the_first_cases_of_the_dataset_only(): void
    {
        $eval = $this->eval();

        $pending = $this->runner()->prepare($eval)->limit(2);

        $this->assertSame(['a', 'b'], $pending->cases()->pluck('id')->all());
        $this->assertSame(['a', 'b'], $pending->run()->results->map(fn (CaseResult $result): string => $result->case->id)->all());
        $this->assertSame(['A', 'B'], $eval->texts);
    }

    #[Test]
    public function the_task_gets_the_model_of_the_run_and_without_one_the_model_that_the_eval_selects(): void
    {
        $eval = $this->eval();
        $runner = $this->runner();

        $runner->prepare($eval)->limit(1)->run();
        $runner->prepare($eval)->limit(1)->usingModel('claude-haiku-5-5')->run();

        $this->assertSame(['claude-sonnet-5-5', 'claude-haiku-5-5'], $eval->models);
    }

    #[Test]
    public function the_result_of_the_run_has_the_model_that_the_eval_selected(): void
    {
        $runner = $this->runner();

        $this->assertSame('claude-sonnet-5-5', $runner->prepare($this->eval())->limit(1)->run()->model);
        $this->assertSame('claude-haiku-5-5', $runner->prepare($this->eval())->limit(1)->usingModel('claude-haiku-5-5')->run()->model);
    }

    #[Test]
    public function each_result_has_the_duration_of_its_task(): void
    {
        $run = $this->runner()->prepare(new FixedOutputEval($this->file, sleepMs: 20))->limit(2)->run();

        $this->assertGreaterThanOrEqual(20, $run->results[0]->durationMs);
        $this->assertGreaterThanOrEqual(20, $run->results[1]->durationMs);
        $this->assertGreaterThanOrEqual(40, $run->durationMs);
    }

    #[Test]
    public function it_calls_the_two_closures_for_each_case_before_and_after_its_task(): void
    {
        $eval = $this->eval();
        $events = [];

        $this->runner()->prepare($eval)
            ->limit(2)
            ->onCaseStart(function (EvalCase $case) use (&$events, $eval): void {
                $events[] = sprintf('start %s, %d tasks', $case->id, count($eval->texts));
            })
            ->onCaseEnd(function (CaseResult $result) use (&$events, $eval): void {
                $events[] = sprintf('end %s, %d tasks', $result->case->id, count($eval->texts));
            })
            ->run();

        $this->assertSame(['start a, 0 tasks', 'end a, 1 tasks', 'start b, 1 tasks', 'end b, 2 tasks'], $events);
    }

    #[Test]
    public function the_settings_of_one_run_do_not_stay_in_the_runner(): void
    {
        $runner = $this->runner();

        $runner->prepare($this->eval())->limit(1)->usingModel('claude-haiku-5-5');
        $eval = $this->eval();
        $run = $runner->prepare($eval)->run();

        $this->assertCount(4, $run->results);
        $this->assertSame(array_fill(0, 4, 'claude-sonnet-5-5'), $eval->models);
    }

    #[Test]
    public function each_result_has_the_cost_of_its_tokens_at_the_prices_of_the_model_and_an_error_costs_nothing(): void
    {
        $run = $this->runner()->prepare($this->eval())->run();

        $this->assertEqualsWithDelta(0.0003, $run->result('a')?->costUsd, 0.0000001);
        $this->assertEqualsWithDelta(0.0032, $run->result('c')?->costUsd, 0.0000001);
        $this->assertSame(0.0, $run->result('d')?->costUsd);
        $this->assertEqualsWithDelta(0.0038, $run->summary()->costUsd(), 0.0000001);
        $this->assertSame(EvalRunStatus::Completed, $run->status);
    }

    #[Test]
    public function the_cost_of_a_result_counts_a_token_of_the_prompt_cache_at_its_price(): void
    {
        $result = $this->runner()->runCase($this->eval(), new EvalCase('cached', 'demo', ['text' => 'E'], ['priority' => 'low']), 'claude-sonnet-5-5');

        // 5,915 input tokens: 4,954 read from the cache, 959 written to it, and 2 at the input price. 122 output tokens.
        $this->assertSame([4954, 959], [$result->output->cacheReadTokens, $result->output->cacheWriteTokens]);
        $this->assertEqualsWithDelta((2 * 2.00 + 4954 * 0.10 + 959 * 2.50 + 122 * 10.00) / 1_000_000, $result->costUsd, 0.0000001);
    }

    #[Test]
    public function it_stops_before_the_next_task_when_the_cost_of_the_run_reaches_the_limit(): void
    {
        $eval = $this->eval();

        $run = $this->runner()->prepare($eval)->maxCost(0.0006)->run();

        $this->assertSame(EvalRunStatus::StoppedAtLimit, $run->status);
        $this->assertSame(['a', 'b'], $run->results->map(fn (CaseResult $result): string => $result->case->id)->all());
        $this->assertSame(['A', 'B'], $eval->texts);
    }

    #[Test]
    public function a_run_below_its_cost_limit_is_completed(): void
    {
        $run = $this->runner()->prepare($this->eval())->maxCost(1.0)->run();

        $this->assertSame(EvalRunStatus::Completed, $run->status);
        $this->assertCount(4, $run->results);
    }

    /**
     * A runner with the prices of one model: 2 USD for one million input tokens, 10 USD for one million output
     * tokens, 0.10 USD for one million tokens read from the prompt cache, and 2.50 USD for one million tokens
     * written to it. An accepted output of the test eval has 100 input tokens and 10 output tokens, so it costs
     * 0.0003 USD.
     */
    private function runner(): EvalRunner
    {
        return new EvalRunner(new Pricing([
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50, 'read_on' => '2026-12-20'],
            'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125, 'read_on' => '2026-12-20'],
        ]));
    }

    private function eval(): FixedOutputEval
    {
        return new FixedOutputEval($this->file);
    }
}
