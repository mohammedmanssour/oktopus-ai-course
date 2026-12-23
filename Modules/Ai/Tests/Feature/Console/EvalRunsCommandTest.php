<?php

namespace Modules\Ai\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Models\EvalRun;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class EvalRunsCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_lists_the_runs_of_the_eval_the_newest_first_with_the_versions_the_model_and_the_score_of_each_field(): void
    {
        Carbon::setTestNow('2026-12-14 13:02:10');
        $baseline = EvalRun::factory()->create(['note' => 'baseline']);
        Carbon::setTestNow('2026-12-14 13:05:42');
        $changed = EvalRun::factory()->withTwoFailedPriorities()->create(['note' => 'without the examples of high']);
        EvalRun::factory()->create(['eval' => 'drafts', 'note' => 'another eval']);

        $this->runs()
            ->expectsOutputToContain(sprintf('%4s  %-16s  %-12s  %-8s  %-18s  %-14s  %-8s  %-8s  %-8s  %-16s  %-7s  %7s  %7s  %8s  %8s  %s', 'Run', 'Date', 'Instructions', 'Dataset', 'Model', 'Score', 'category', 'priority', 'language', 'is_safety_report', 'amounts', 'Input', 'Output', 'Duration', 'Cost', 'Note'))
            ->expectsOutputToContain(sprintf('%4d  2026-12-14 13:05  32825585      c4d1e8f0  claude-sonnet-5-5   36/38 (94.7%%)   100.0%%    94.7%%     100.0%%    100.0%%            100.0%%    87,998    5,121    61.9 s   $0.2272  without the examples of high', $changed->id))
            ->expectsOutputToContain(sprintf('%4d  2026-12-14 13:02  125e7044      c4d1e8f0  claude-sonnet-5-5   38/38 (100.0%%)  100.0%%    100.0%%    100.0%%    100.0%%            100.0%%    90,012    5,201    55.8 s   $0.2320  baseline', $baseline->id))
            ->doesntExpectOutputToContain('another eval')
            ->assertSuccessful();
    }

    #[Test]
    public function the_newest_run_is_first_and_the_last_option_limits_the_number_of_runs(): void
    {
        $first = EvalRun::factory()->create(['note' => 'first']);
        $second = EvalRun::factory()->create(['note' => 'second']);
        $third = EvalRun::factory()->create(['note' => 'third']);

        $this->assertSame(0, Artisan::call('ai:eval:runs', ['eval' => 'triage', '--last' => '2']));
        $output = Artisan::output();

        $this->assertStringContainsString('third', $output);
        $this->assertStringContainsString('second', $output);
        $this->assertStringNotContainsString('first', $output);
        $this->assertLessThan(strpos($output, 'second'), strpos($output, 'third'));
        $this->assertSame([$first->id, $second->id, $third->id], EvalRun::query()->orderBy('id')->pluck('id')->all());
    }

    #[Test]
    public function a_run_with_provider_errors_and_a_run_that_stopped_at_the_limit_have_a_mark_after_the_score(): void
    {
        EvalRun::factory()->create(['answered' => 37, 'passed' => 37, 'errors' => 1]);
        EvalRun::factory()->create(['status' => EvalRunStatus::StoppedAtLimit, 'cases' => 10, 'answered' => 10, 'passed' => 10]);

        $this->runs()
            ->expectsOutputToContain('37/37 (100.0%) !')
            ->expectsOutputToContain('10/10 (100.0%) *')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_stored_before_the_price_table_existed_has_no_cost(): void
    {
        EvalRun::factory()->create(['cost_usd' => null, 'note' => 'before the price table']);

        $this->runs()
            ->expectsOutputToContain('55.8 s         -  before the price table')
            ->assertSuccessful();
    }

    #[Test]
    public function without_a_stored_run_it_says_so(): void
    {
        $this->runs()
            ->expectsOutputToContain('No run of the eval triage is stored. Run it with ai:eval triage.')
            ->assertSuccessful();
    }

    #[Test]
    public function an_unknown_eval_fails_and_names_the_evals(): void
    {
        $this->runs(['eval' => 'drafts'])
            ->expectsOutputToContain('No eval has the name drafts. The evals: triage, assistant, conversation, answers, retrieval.')
            ->assertFailed();
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['ten'])]
    public function a_last_that_is_not_a_number_above_zero_fails(string $last): void
    {
        $this->runs(['--last' => $last])
            ->expectsOutputToContain('The number of runs must be a number above zero.')
            ->assertFailed();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function runs(array $parameters = []): PendingCommand
    {
        $command = $this->artisan('ai:eval:runs', ['eval' => 'triage', ...$parameters]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
