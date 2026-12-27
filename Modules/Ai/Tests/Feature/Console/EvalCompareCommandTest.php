<?php

namespace Modules\Ai\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Models\EvalCaseResult;
use Modules\Ai\Models\EvalRun;
use Modules\Ai\Tests\Support\GroupedEval;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvalCompareCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string Format = '%-30s  %-9s  %-9s  %9s  %9s  %7s  %5s  %5s';

    #[Test]
    public function it_compares_each_case_and_passes_when_no_case_that_passed_fails(): void
    {
        $base = $this->evalRun(passed: 1, scored: 2, inputTokens: 76715);
        $this->caseOf($base, 'omar-lifetime-total', EvalCaseStatus::Failed, 66715, 4);
        $this->caseOf($base, 'layla-fare-rule', EvalCaseStatus::Passed, 10000, 2);
        $change = $this->evalRun(passed: 2, scored: 2, inputTokens: 30112);
        $this->caseOf($change, 'omar-lifetime-total', EvalCaseStatus::Passed, 20112, 2);
        $this->caseOf($change, 'layla-fare-rule', EvalCaseStatus::Passed, 10000, 2);

        $this->compare($base, $change)
            ->expectsOutputToContain(sprintf('Run %d and run %d of the eval assistant.', $base->id, $change->id))
            ->expectsOutputToContain(sprintf(self::Format, 'Case', 'Run '.$base->id, 'Run '.$change->id, 'Input '.$base->id, 'Input '.$change->id, 'Change', 'Steps', 'Steps'))
            ->expectsOutputToContain(sprintf(self::Format, 'omar-lifetime-total', 'FAIL', 'ok', '66,715', '20,112', '-69.9%', '4', '2'))
            ->expectsOutputToContain(sprintf(self::Format, 'layla-fare-rule', 'ok', 'ok', '10,000', '10,000', '0.0%', '2', '2'))
            ->expectsOutputToContain(sprintf(self::Format, 'Total', '1/2', '2/2', '76,715', '30,112', '-60.7%', '', ''))
            ->expectsOutputToContain(sprintf('Verdict: no case that passed in run %d fails in run %d. The input tokens changed by -60.7%%.', $base->id, $change->id))
            ->assertSuccessful();
    }

    #[Test]
    public function each_run_line_has_the_cost_and_the_cache_rate_and_the_verdict_has_the_change_of_the_cost(): void
    {
        $base = $this->evalRun(passed: 21, scored: 21, inputTokens: 210000);
        $base->update(['cost_usd' => 0.5, 'cache_read_tokens' => null, 'cache_write_tokens' => null]);
        $change = $this->evalRun(passed: 21, scored: 21, inputTokens: 212000);
        $change->update(['cost_usd' => 0.2, 'cache_read_tokens' => 159000, 'cache_write_tokens' => 21000]);

        $this->compare($base, $change)
            ->expectsOutputToContain('model claude-sonnet-5-5, cost $0.5000, cache rate -.')
            ->expectsOutputToContain('model claude-sonnet-5-5, cost $0.2000, cache rate 75.0%.')
            ->expectsOutputToContain('The input tokens changed by +1.0%. The cost changed by -60.0%.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_case_that_passed_and_now_fails_fails_the_command(): void
    {
        $base = $this->evalRun(passed: 2, scored: 2, inputTokens: 20000);
        $this->caseOf($base, 'karim-rider-november', EvalCaseStatus::Passed, 10000, 2);
        $this->caseOf($base, 'layla-fare-rule', EvalCaseStatus::Passed, 10000, 2);
        $change = $this->evalRun(passed: 0, scored: 2, inputTokens: 8000);
        $this->caseOf($change, 'karim-rider-november', EvalCaseStatus::Failed, 4000, 2);
        $this->caseOf($change, 'layla-fare-rule', EvalCaseStatus::NotValid, 4000, 1);

        $this->compare($base, $change)
            ->expectsOutputToContain(sprintf('Verdict: 2 cases that passed in run %d fail in run %d: karim-rider-november, layla-fare-rule. The input tokens changed by -60.0%%.', $base->id, $change->id))
            ->assertFailed();
    }

    #[Test]
    public function a_provider_error_in_the_change_decides_nothing_and_fails_the_command(): void
    {
        $base = $this->evalRun(passed: 1, scored: 1, inputTokens: 10000);
        $this->caseOf($base, 'layla-fare-rule', EvalCaseStatus::Passed, 10000, 2);
        $change = $this->evalRun(passed: 0, scored: 0, inputTokens: 0);
        $this->caseOf($change, 'layla-fare-rule', EvalCaseStatus::Error, 0, null);

        $this->compare($base, $change)
            ->expectsOutputToContain(sprintf(self::Format, 'layla-fare-rule', 'ok', 'ERROR', '10,000', '0', '-100.0%', '2', '-'))
            ->expectsOutputToContain(sprintf('Verdict: run %d has provider errors in layla-fare-rule. A case without an answer decides nothing: run it again.', $change->id))
            ->assertFailed();
    }

    #[Test]
    public function a_case_that_is_only_in_one_run_has_a_dash_in_the_other(): void
    {
        $base = $this->evalRun(passed: 1, scored: 1, inputTokens: 10000);
        $this->caseOf($base, 'layla-fare-rule', EvalCaseStatus::Passed, 10000, 2);
        $change = $this->evalRun(passed: 2, scored: 2, inputTokens: 19000, dataset: 'd5e6f7a8');
        $this->caseOf($change, 'layla-fare-rule', EvalCaseStatus::Passed, 9000, 2);
        $this->caseOf($change, 'omar-empty-period', EvalCaseStatus::Passed, 10000, 2);

        $this->compare($base, $change)
            ->expectsOutputToContain('The datasets are different versions. A case that is only in one run has a "-" in the other.')
            ->expectsOutputToContain(sprintf(self::Format, 'omar-empty-period', '-', 'ok', '-', '10,000', '-', '-', '2'))
            ->assertSuccessful();
    }

    #[Test]
    public function an_eval_with_metrics_shows_each_metric_of_each_group_in_the_two_runs(): void
    {
        $this->app->make(EvalRegistry::class)->register(GroupedEval::class);
        $base = EvalRun::factory()->create(['eval' => 'grouped']);
        $change = EvalRun::factory()->create(['eval' => 'grouped']);
        EvalCaseResult::factory()->for($base, 'run')->create(['case_id' => 'first-1', 'group' => 'first', 'answer' => ['rank' => 1]]);
        EvalCaseResult::factory()->for($base, 'run')->create(['case_id' => 'second-1', 'group' => 'second', 'answer' => ['letter' => 'c']]);
        EvalCaseResult::factory()->for($change, 'run')->create(['case_id' => 'first-1', 'group' => 'first', 'answer' => ['rank' => 4]]);
        EvalCaseResult::factory()->for($change, 'run')->create(['case_id' => 'third-1', 'group' => 'third', 'answer' => ['rank' => 2]]);
        $format = '%-12s  %-14s  %-16s  %-16s';

        $this->compare($base, $change)
            ->expectsOutputToContain(sprintf($format, 'Group', 'Metric', "Run {$base->id}", "Run {$change->id}"))
            ->expectsOutputToContain(sprintf($format, 'first', 'recall_at_5', '1/1 (100.0%)', '1/1 (100.0%)'))
            ->expectsOutputToContain(sprintf($format, 'first', 'mrr', '1.000', '0.250'))
            ->expectsOutputToContain(sprintf($format, 'third', 'mrr', '-', '0.500'))
            ->doesntExpectOutputToContain(sprintf($format, 'second', 'mrr', '-', '-'))
            ->assertSuccessful();
    }

    #[Test]
    public function an_eval_with_no_metrics_has_no_table_of_them(): void
    {
        $base = $this->evalRun(passed: 1, scored: 1, inputTokens: 10000);
        $this->caseOf($base, 'layla-fare-rule', EvalCaseStatus::Passed, 10000, 2);

        $this->compare($base, $base)
            ->doesntExpectOutputToContain('Metric')
            ->assertSuccessful();
    }

    #[Test]
    public function two_runs_of_different_evals_and_an_unknown_run_are_errors(): void
    {
        $assistant = $this->evalRun(passed: 1, scored: 1, inputTokens: 10000);
        $triage = EvalRun::factory()->create();

        $this->compare($assistant, $triage)
            ->expectsOutputToContain(sprintf('Run %d is a run of assistant, and run %d is a run of triage. Compare two runs of one eval.', $assistant->id, $triage->id))
            ->assertFailed();

        $this->command('ai:eval:compare', ['base' => $assistant->id, 'change' => 999])
            ->expectsOutputToContain('No run has the id 999. The command ai:eval:runs lists the runs of an eval.')
            ->assertFailed();
    }

    private function compare(EvalRun $base, EvalRun $change): PendingCommand
    {
        return $this->command('ai:eval:compare', ['base' => $base->id, 'change' => $change->id]);
    }

    private function evalRun(int $passed, int $scored, int $inputTokens, string $dataset = 'c4d1e8f0'): EvalRun
    {
        return EvalRun::factory()->create([
            'eval' => 'assistant',
            'passed' => $passed,
            'answered' => $scored,
            'cases' => $scored,
            'input_tokens' => $inputTokens,
            'dataset_version' => $dataset,
        ]);
    }

    private function caseOf(EvalRun $run, string $caseId, EvalCaseStatus $status, int $inputTokens, ?int $steps): void
    {
        EvalCaseResult::factory()->for($run, 'run')->create([
            'case_id' => $caseId,
            'status' => $status,
            'input_tokens' => $inputTokens,
            'steps' => $steps,
            'invocation_id' => $steps === null ? null : '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10',
        ]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function command(string $name, array $parameters = []): PendingCommand
    {
        $command = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
