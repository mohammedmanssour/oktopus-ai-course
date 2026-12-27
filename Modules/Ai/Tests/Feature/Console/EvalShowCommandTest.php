<?php

namespace Modules\Ai\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Models\EvalCaseResult;
use Modules\Ai\Models\EvalRun;
use Modules\Ai\Tests\Support\GroupedEval;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvalShowCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_what_was_measured_the_scores_and_each_case_that_did_not_pass_with_its_two_values(): void
    {
        Carbon::setTestNow('2026-12-14 13:05:42');
        $run = EvalRun::factory()->withTwoFailedPriorities()->create(['note' => 'without the examples of high']);
        EvalCaseResult::factory()->for($run, 'run')->create();
        EvalCaseResult::factory()->for($run, 'run')->failedPriority()->create();
        EvalCaseResult::factory()->for($run, 'run')->failedPriority()->create(['case_id' => 'reserved-amount-en']);

        $this->show($run)
            ->expectsOutputToContain(sprintf('Run %d: triage, 2026-12-14 13:05:42, completed.', $run->id))
            ->expectsOutputToContain('Note: without the examples of high')
            ->expectsOutputToContain('Instructions: 32825585. Dataset: c4d1e8f0. Model: claude-sonnet-5-5.')
            ->expectsOutputToContain('Cases: 38. Answered: 38. Passed: 36 (94.7%). Not valid: 0. Provider errors: 0.')
            ->expectsOutputToContain('category: 38/38 (100.0%). priority: 36/38 (94.7%). language: 36/36 (100.0%). is_safety_report: 38/38 (100.0%). amounts: 35/35 (100.0%).')
            ->expectsOutputToContain('Input tokens: 87,998. Output tokens: 5,121. Duration: 61.9 s. Cost: $0.2272.')
            ->expectsOutputToContain('Cases that did not pass:')
            ->expectsOutputToContain(sprintf('  %-30s  priority: expected "high", got "normal"', 'demo-18'))
            ->expectsOutputToContain(sprintf('  %-30s  priority: expected "high", got "normal"', 'reserved-amount-en'))
            ->doesntExpectOutputToContain('demo-01')
            ->doesntExpectOutputToContain('A run with provider errors')
            ->assertSuccessful();
    }

    #[Test]
    public function an_answer_that_is_not_valid_and_an_error_of_the_ai_provider_have_their_own_lines(): void
    {
        $run = EvalRun::factory()->create(['answered' => 37, 'passed' => 36, 'not_valid' => 1, 'errors' => 1]);
        EvalCaseResult::factory()->for($run, 'run')->notValid()->create();
        EvalCaseResult::factory()->for($run, 'run')->error()->create();

        $this->show($run)
            ->expectsOutputToContain('Cases: 38. Answered: 37. Passed: 36 (97.3%). Not valid: 1. Provider errors: 1.')
            ->expectsOutputToContain('A run with provider errors does not decide a change: its score covers fewer cases than the dataset has.')
            ->expectsOutputToContain(sprintf('  %-30s  the answer is not valid: not_valid (summary)', 'demo-08'))
            ->expectsOutputToContain(sprintf('  %-30s  ERROR: The assistant is unavailable. Try again later.', 'demo-02'))
            ->assertSuccessful();
    }

    #[Test]
    public function a_case_that_did_not_pass_names_its_steps_and_the_run_of_the_agent(): void
    {
        $run = EvalRun::factory()->withTwoFailedPriorities()->create();
        EvalCaseResult::factory()->for($run, 'run')->failedPriority()->create(['invocation_id' => '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10', 'steps' => 1]);
        EvalCaseResult::factory()->for($run, 'run')->failedPriority()->create(['case_id' => 'omar-lifetime-total', 'invocation_id' => '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f11', 'steps' => 4]);

        $this->show($run)
            ->expectsOutputToContain(sprintf('  %-30s  1 step. Read its steps with ai:context:show 019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10.', ''))
            ->expectsOutputToContain(sprintf('  %-30s  4 steps. Read its steps with ai:context:show 019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f11.', ''))
            ->assertSuccessful();
    }

    #[Test]
    public function a_case_that_is_a_conversation_shows_the_tokens_of_each_turn_and_the_id_of_the_conversation(): void
    {
        $run = EvalRun::factory()->create(['eval' => 'conversation']);
        EvalCaseResult::factory()->for($run, 'run')->create([
            'case_id' => 'omar-long',
            'answer' => [
                'conversation_id' => '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77',
                'last_turn' => 2,
                'stop' => 'conversation_full',
                'turns' => [
                    ['turn' => 1, 'steps' => 2, 'first_step_input_tokens' => 4811, 'input_tokens' => 10617, 'output_tokens' => 287, 'context_share' => 0.49, 'is_complete' => true],
                    ['turn' => 2, 'steps' => 2, 'first_step_input_tokens' => 11116, 'input_tokens' => 23013, 'output_tokens' => 700, 'context_share' => 1.04, 'is_complete' => false],
                ],
            ],
        ]);

        $this->show($run)
            ->expectsOutputToContain('Turns of omar-long: the last turn is 2, and the conversation stopped with the state conversation_full.')
            ->expectsOutputToContain(sprintf('  %4s  %5s  %10s  %8s  %6s  %6s  %5s', 'Turn', 'Steps', 'First step', 'Input', 'Cached', 'Output', 'Limit'))
            ->expectsOutputToContain(sprintf('  %4s  %5s  %10s  %8s  %6s  %6s  %5s', '1', '2', '4,811', '10,617', '-', '287', '49%'))
            ->expectsOutputToContain(sprintf('  %4s  %5s  %10s  %8s  %6s  %6s  %5s', '2', '2!', '11,116', '23,013', '-', '700', '104%'))
            ->expectsOutputToContain('Read the context of each turn with ai:context:conversation 019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_in_which_each_case_passed_says_so_and_a_run_without_a_note_has_no_note_line(): void
    {
        $run = EvalRun::factory()->create();
        EvalCaseResult::factory()->for($run, 'run')->create();

        $this->show($run)
            ->expectsOutputToContain('Each case passed.')
            ->doesntExpectOutputToContain('Note:')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_that_stopped_at_the_limit_says_so(): void
    {
        Carbon::setTestNow('2026-12-14 14:00:00');
        $run = EvalRun::factory()->create(['status' => EvalRunStatus::StoppedAtLimit, 'cases' => 4, 'answered' => 4, 'passed' => 4, 'cost_usd' => 0.0224]);

        $this->show($run)
            ->expectsOutputToContain(sprintf('Run %d: triage, 2026-12-14 14:00:00, stopped at the cost limit.', $run->id))
            ->expectsOutputToContain('Cost: $0.0224.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_stored_before_the_price_table_existed_has_an_unknown_cost(): void
    {
        $run = EvalRun::factory()->create(['cost_usd' => null]);

        $this->show($run)
            ->expectsOutputToContain('Duration: 55.8 s. Cost: unknown.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_of_an_eval_that_reads_a_stream_shows_the_median_and_the_longest_times(): void
    {
        $run = EvalRun::factory()->create();
        EvalCaseResult::factory()->for($run, 'run')->create(['case_id' => 'omar-fare-rule', 'first_text_ms' => 1200, 'duration_ms' => 2000]);
        EvalCaseResult::factory()->for($run, 'run')->create(['case_id' => 'layla-airport-attached', 'first_text_ms' => 4000, 'duration_ms' => 6000]);
        EvalCaseResult::factory()->for($run, 'run')->create(['case_id' => 'omar-lifetime-total', 'first_text_ms' => 14100, 'duration_ms' => 14200]);
        EvalCaseResult::factory()->for($run, 'run')->error()->create(['duration_ms' => 900]);

        $this->show($run)
            ->expectsOutputToContain('Time to the first text: median 4.0 s, longest 14.1 s. Time of a case: median 4.0 s, longest 14.2 s.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_of_an_eval_that_reads_no_stream_has_no_line_of_the_times(): void
    {
        $run = EvalRun::factory()->create();
        EvalCaseResult::factory()->for($run, 'run')->create();

        $this->show($run)
            ->doesntExpectOutputToContain('Time to the first text')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_whose_cases_have_groups_shows_the_score_of_each_group(): void
    {
        $run = EvalRun::factory()->create(['eval' => 'retrieval', 'cases' => 3, 'answered' => 2, 'passed' => 1, 'errors' => 1, 'scores' => ['hit_at_1' => ['correct' => 1, 'scored' => 2], 'hit_at_k' => ['correct' => 2, 'scored' => 2]]]);
        $checks = fn (bool $first): array => [
            ['field' => 'hit_at_1', 'expected' => ['cancel-a-trip'], 'actual' => [$first ? 'cancel-a-trip' : 'when-the-driver-cancels'], 'passed' => $first],
            ['field' => 'hit_at_k', 'expected' => ['cancel-a-trip'], 'actual' => ['when-the-driver-cancels', 'cancel-a-trip'], 'passed' => true],
        ];
        EvalCaseResult::factory()->for($run, 'run')->create(['case_id' => 'rania-cancel-ar', 'group' => 'answered', 'checks' => $checks(true)]);
        EvalCaseResult::factory()->for($run, 'run')->create(['case_id' => 'omar-cancellation-fee', 'group' => 'answered', 'status' => EvalCaseStatus::Failed, 'checks' => $checks(false)]);
        EvalCaseResult::factory()->for($run, 'run')->error()->create(['case_id' => 'promotion-code', 'group' => 'none']);

        $this->show($run)
            ->expectsOutputToContain('Scores of each group:')
            ->expectsOutputToContain('  answered: 2 cases. Passed: 1/2 (50.0%). hit_at_1: 1/2 (50.0%). hit_at_k: 2/2 (100.0%).')
            ->expectsOutputToContain('  none: 1 case. Passed: 0/0 (-).')
            ->assertSuccessful();
    }

    #[Test]
    public function the_metrics_come_from_the_stored_answers_and_a_case_with_an_error_is_not_in_them(): void
    {
        $this->app->make(EvalRegistry::class)->register(GroupedEval::class);
        $run = EvalRun::factory()->create(['eval' => 'grouped']);
        EvalCaseResult::factory()->for($run, 'run')->create(['case_id' => 'first-1', 'group' => 'first', 'checks' => [], 'answer' => ['rank' => 1]]);
        EvalCaseResult::factory()->for($run, 'run')->create(['case_id' => 'first-2', 'group' => 'first', 'checks' => [], 'answer' => ['rank' => null]]);
        EvalCaseResult::factory()->for($run, 'run')->error()->create(['case_id' => 'first-3', 'group' => 'first']);

        $this->show($run)
            ->expectsOutputToContain('  first: 3 cases. Passed: 2/2 (100.0%). recall_at_5: 1/2 (50.0%). mrr: 0.500.')
            ->expectsOutputToContain('recall_at_5: 1/2 (50.0%). mrr: 0.500.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_that_was_stored_before_the_metrics_has_no_line_of_them(): void
    {
        $this->app->make(EvalRegistry::class)->register(GroupedEval::class);
        $run = EvalRun::factory()->create(['eval' => 'grouped']);
        EvalCaseResult::factory()->for($run, 'run')->create(['case_id' => 'first-1', 'group' => 'first', 'answer' => ['letter' => 'a']]);

        $this->show($run)
            ->doesntExpectOutputToContain('recall_at_5')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_whose_cases_have_no_group_has_no_line_of_the_groups(): void
    {
        $run = EvalRun::factory()->create();
        EvalCaseResult::factory()->for($run, 'run')->create();

        $this->show($run)
            ->doesntExpectOutputToContain('Scores of each group:')
            ->assertSuccessful();
    }

    #[Test]
    public function an_unknown_run_fails(): void
    {
        $command = $this->artisan('ai:eval:show', ['run' => '99']);
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command
            ->expectsOutputToContain('No run has the id 99. The command ai:eval:runs lists the runs of an eval.')
            ->assertFailed();

        $command = $this->artisan('ai:eval:show', ['run' => 'last']);
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('No run has the id last.')->assertFailed()->run();
    }

    private function show(EvalRun $run): PendingCommand
    {
        $command = $this->artisan('ai:eval:show', ['run' => (string) $run->id]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
