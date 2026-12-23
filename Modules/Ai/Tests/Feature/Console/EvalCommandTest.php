<?php

namespace Modules\Ai\Tests\Feature\Console;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Models\EvalCaseResult;
use Modules\Ai\Models\EvalRun;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Evals\TriageEval;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The command runs the triage eval with a fake that answers each case from the expected values of the
 * dataset: a model that is correct each time, except where a test changes one answer.
 */
class EvalCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_runs_each_case_of_the_dataset_and_shows_the_score_of_each_field(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset();

        $this->runEval()
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6s  %6s  %8s', 'Case', 'category', 'priority', 'language', 'is_safety_report', 'amounts', 'Input', 'Output', 'Cost'))
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6d  %6d  %8s', 'demo-01', 'ok', 'ok', 'ok', 'ok', 'ok', 0, 0, '$0.0000'))
            ->expectsOutputToContain("Cases: {$count}. Answered: {$count}. Passed: {$count} (100.0%). Not valid: 0. Provider errors: 0.")
            ->expectsOutputToContain("category: {$count}/{$count} (100.0%). priority: {$count}/{$count} (100.0%).")
            ->expectsOutputToContain('Input tokens: 0 (cache rate -: 0 read, 0 written). Output tokens: 0. Duration: ')
            ->expectsOutputToContain('. Real cost: $0.0000.')
            ->assertSuccessful();

        SupportRequestTriageAgent::assertPromptedTimes($count);
    }

    #[Test]
    public function a_wrong_value_is_a_failed_check_and_the_output_names_the_case_the_field_and_the_two_values(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset(['demo-05' => ['priority' => 'normal']]);

        $this->runEval()
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6d  %6d  %8s', 'demo-05', 'ok', 'FAIL', 'ok', 'ok', 'ok', 0, 0, '$0.0000'))
            ->expectsOutputToContain('Failed checks:')
            ->expectsOutputToContain('demo-05  priority: expected "high", got "normal"')
            ->expectsOutputToContain(sprintf('Cases: %d. Answered: %d. Passed: %d (%s). Not valid: 0. Provider errors: 0.', $count, $count, $count - 1, number_format(($count - 1) / $count * 100, 1).'%'))
            ->expectsOutputToContain(sprintf('priority: %d/%d (%s)', $count - 1, $count, number_format(($count - 1) / $count * 100, 1).'%'))
            ->assertSuccessful();
    }

    #[Test]
    public function a_field_without_an_expected_value_is_not_scored(): void
    {
        $cases = (new TriageEval)->dataset()->cases;
        $withAmounts = $cases->filter(fn (EvalCase $case): bool => $case->hasExpectedValueFor('amounts'))->count();
        $this->agentAnswersFromTheDataset();

        $this->runEval()
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6d  %6d  %8s', 'demo-03', 'ok', 'ok', 'ok', 'ok', '-', 0, 0, '$0.0000'))
            ->expectsOutputToContain(sprintf('amounts: %d/%d (100.0%%)', $withAmounts, $withAmounts))
            ->assertSuccessful();

        $this->assertLessThan(count($cases), $withAmounts);
    }

    #[Test]
    public function an_answer_that_is_not_valid_is_a_failed_case_with_its_reason(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset(['demo-08' => ['summary' => str_repeat('a', SupportRequestTriageAgent::MaxSummaryLength + 1)]]);

        $this->runEval()
            ->expectsOutputToContain(sprintf('%-30s  NOT VALID: %s', 'demo-08', 'not_valid (summary)'))
            ->expectsOutputToContain('demo-08  the answer is not valid: not_valid (summary)')
            ->expectsOutputToContain(sprintf('Cases: %d. Answered: %d. Passed: %d (%s). Not valid: 1. Provider errors: 0.', $count, $count, $count - 1, number_format(($count - 1) / $count * 100, 1).'%'))
            ->assertSuccessful();
    }

    #[Test]
    public function an_error_of_the_ai_provider_does_not_stop_the_run_and_the_command_fails_at_the_end(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset(['demo-02' => fn () => throw ProviderOverloadedException::forProvider('anthropic')]);

        $this->runEval()
            ->expectsOutputToContain(sprintf('%-30s  ERROR: The assistant is unavailable. Try again later.', 'demo-02'))
            ->expectsOutputToContain(sprintf('Cases: %d. Answered: %d. Passed: %d (100.0%%). Not valid: 0. Provider errors: 1.', $count, $count - 1, $count - 1))
            ->assertFailed();

        SupportRequestTriageAgent::assertPromptedTimes($count);
    }

    #[Test]
    public function it_stores_the_run_with_what_was_measured_its_scores_and_one_row_for_each_case(): void
    {
        config(['support.triage.model' => 'claude-sonnet-5-5']);
        $eval = new TriageEval;
        $count = $eval->dataset()->count();
        $this->agentAnswersFromTheDataset(['demo-18' => ['priority' => 'normal']]);

        $this->runEval(['--note' => 'without the examples of high'])
            ->expectsOutputToContain(sprintf(': instructions %s, dataset %s, model claude-sonnet-5-5, completed. Read it with ai:eval:show ', $eval->instructionsVersion(), $eval->dataset()->version))
            ->assertSuccessful();

        $run = EvalRun::query()->sole();
        $this->assertSame('triage', $run->eval);
        $this->assertSame('without the examples of high', $run->note);
        $this->assertSame(EvalRunStatus::Completed, $run->status);
        $this->assertSame('claude-sonnet-5-5', $run->model);
        $this->assertSame($eval->instructionsVersion(), $run->instructions_version);
        $this->assertSame($eval->dataset()->version, $run->dataset_version);
        $this->assertSame([$count, $count, $count - 1, 0, 0], [$run->cases, $run->answered, $run->passed, $run->not_valid, $run->errors]);
        $this->assertSame(['correct' => $count - 1, 'scored' => $count], $run->scores['priority']);
        $this->assertSame(['correct' => $count, 'scored' => $count], $run->scores['category']);
        $this->assertSame([0, 0], [$run->input_tokens, $run->output_tokens]);
        $this->assertSame($count, $run->caseResults()->count());

        $failed = $run->caseResults()->where('case_id', 'demo-18')->sole();
        $this->assertSame(EvalCaseStatus::Failed, $failed->status);
        $this->assertSame([['field' => 'priority', 'expected' => 'high', 'actual' => 'normal', 'passed' => false]], $failed->failedChecks());
        $this->assertSame('normal', $failed->answer['priority'] ?? null);
        $this->assertSame('What occurred, and what the writer asks for.', $failed->answer['summary'] ?? null);
        $this->assertNull($failed->failure_reason);

        $passed = $run->caseResults()->where('case_id', 'demo-01')->sole();
        $this->assertSame(EvalCaseStatus::Passed, $passed->status);
        $this->assertSame(5, count($passed->checks ?? []));
        $this->assertSame([9040, 10090], $passed->answer['amounts'] ?? null);
        $this->assertNull($passed->first_text_ms);
        $this->assertSame(1, $passed->steps);
        $this->assertSame(36, strlen((string) $passed->invocation_id));
    }

    #[Test]
    public function a_run_of_an_eval_that_reads_no_stream_has_no_line_of_the_times(): void
    {
        $this->agentAnswersFromTheDataset();

        $this->runEval()
            ->doesntExpectOutputToContain('Time to the first text')
            ->assertSuccessful();
    }

    #[Test]
    public function a_case_with_an_error_of_the_ai_provider_is_stored_with_the_error_and_without_an_answer(): void
    {
        $this->agentAnswersFromTheDataset([
            'demo-02' => fn () => throw ProviderOverloadedException::forProvider('anthropic'),
            'demo-08' => ['summary' => str_repeat('a', SupportRequestTriageAgent::MaxSummaryLength + 1)],
        ]);

        $this->runEval()->assertFailed();

        $run = EvalRun::query()->sole();
        $this->assertSame([1, 1], [$run->errors, $run->not_valid]);
        $this->assertSame($run->cases - 1, $run->answered);

        $error = EvalCaseResult::query()->where('case_id', 'demo-02')->sole();
        $this->assertSame(EvalCaseStatus::Error, $error->status);
        $this->assertSame('The assistant is unavailable. Try again later.', $error->error);
        $this->assertNull($error->checks);
        $this->assertNull($error->answer);

        $notValid = EvalCaseResult::query()->where('case_id', 'demo-08')->sole();
        $this->assertSame(EvalCaseStatus::NotValid, $notValid->status);
        $this->assertSame('not_valid (summary)', $notValid->failure_reason);
        $this->assertNull($notValid->checks);
        $this->assertNull($notValid->answer);
    }

    #[Test]
    public function without_a_note_the_run_has_none_and_a_run_that_was_cancelled_stores_nothing(): void
    {
        $this->agentAnswersFromTheDataset();

        $this->eval()->expectsConfirmation('Are you sure you want to run this command?', 'no')->assertFailed();
        $this->assertSame(0, EvalRun::query()->count());

        $this->runEval(['--limit' => '2'])->assertSuccessful();

        $run = EvalRun::query()->sole();
        $this->assertNull($run->note);
        $this->assertSame(2, $run->cases);
        $this->assertSame(['demo-01', 'demo-02'], $run->caseResults()->orderBy('id')->pluck('case_id')->all());
    }

    #[Test]
    public function the_limit_runs_the_first_cases_of_the_dataset_only(): void
    {
        $this->agentAnswersFromTheDataset();

        $this->runEval(['--limit' => '3'])
            ->expectsOutputToContain('Cases: 3. Answered: 3. Passed: 3 (100.0%).')
            ->assertSuccessful();

        SupportRequestTriageAgent::assertPromptedTimes(3);
        SupportRequestTriageAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'about my trip to the airport today'));
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['-1'])]
    #[TestWith(['ten'])]
    #[TestWith(['1.5'])]
    public function a_limit_that_is_not_a_number_above_zero_fails_and_makes_no_request(string $limit): void
    {
        $this->eval(['--limit' => $limit])
            ->expectsOutputToContain('The limit must be a number above zero.')
            ->assertFailed();

        SupportRequestTriageAgent::assertNeverPrompted();
    }

    #[Test]
    public function without_the_option_it_uses_the_model_of_the_triage_in_the_configuration_and_with_it_the_model_of_the_option(): void
    {
        config(['support.triage.model' => 'claude-sonnet-5-5']);
        $this->agentAnswersFromTheDataset();

        $this->runEval(['--limit' => '1'])->assertSuccessful();
        $this->runEval(['--limit' => '1', '--model' => 'claude-haiku-5-5'])->assertSuccessful();

        SupportRequestTriageAgent::assertPromptedTimes(2);
        SupportRequestTriageAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-sonnet-5-5');
        SupportRequestTriageAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5');
        $this->assertSame(['claude-sonnet-5-5', 'claude-haiku-5-5'], EvalRun::query()->orderBy('id')->pluck('model')->all());
    }

    #[Test]
    public function it_states_the_number_of_requests_and_makes_no_request_without_a_yes_also_outside_production(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset();

        $this->eval()
            ->expectsOutputToContain(strtoupper("This makes {$count} requests to the AI provider."))
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->expectsOutputToContain('Command cancelled.')
            ->assertFailed();

        SupportRequestTriageAgent::assertNeverPrompted();
    }

    #[Test]
    public function the_force_option_runs_it_without_a_question(): void
    {
        $this->agentAnswersFromTheDataset();

        $this->eval(['--limit' => '2', '--force' => true])
            ->expectsOutputToContain('Cases: 2. Answered: 2. Passed: 2 (100.0%).')
            ->assertSuccessful();

        SupportRequestTriageAgent::assertPromptedTimes(2);
    }

    #[Test]
    public function an_unknown_eval_fails_and_names_the_evals(): void
    {
        $this->eval(['eval' => 'drafts'])
            ->expectsOutputToContain('No eval has the name drafts. The evals: triage, assistant, conversation, answers, retrieval.')
            ->assertFailed();

        SupportRequestTriageAgent::assertNeverPrompted();
    }

    #[Test]
    public function before_the_question_it_states_the_prices_of_the_model_and_the_estimate_from_the_configuration_for_the_first_run(): void
    {
        config(['evals.first_run_tokens' => ['input' => 2500, 'output' => 200], 'evals.max_cost_per_run_usd' => 1.0]);
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset();

        $this->eval()
            ->expectsOutputToContain('Model: claude-sonnet-5-5. For one million tokens: input $2.00, output $10.00, read from the cache $0.10, written to the cache $2.50 (prices read on 2026-12-20).')
            ->expectsOutputToContain(sprintf('Estimated cost: $%s for %d cases, from the first-run tokens of the configuration (2,500 input and 200 output tokens for each case).', number_format($count * 0.007, 4), $count))
            ->expectsOutputToContain('Cost limit of this run: $1.0000.')
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        SupportRequestTriageAgent::assertNeverPrompted();
    }

    #[Test]
    public function after_a_completed_run_the_estimate_uses_the_mean_tokens_of_the_last_run_and_the_option_changes_the_limit(): void
    {
        $last = EvalRun::factory()->create(['input_tokens' => 90012, 'output_tokens' => 5201, 'answered' => 38]);
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset();

        $this->eval(['--max-cost' => '0.50'])
            ->expectsOutputToContain(sprintf('Estimated cost: $%s for %d cases, from the mean tokens of run %d (2,369 input and 137 output tokens for each case).', number_format($count * (2369 * 2.00 + 137 * 10.00) / 1_000_000, 4), $count, $last->id))
            ->expectsOutputToContain('Cost limit of this run: $0.5000.')
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        $this->assertSame(0.5, config('evals.max_cost_per_run_usd'), 'An eval with many requests in one case checks the limit of the option.');
    }

    #[Test]
    public function a_model_without_a_price_fails_before_the_question_and_makes_no_request(): void
    {
        $this->agentAnswersFromTheDataset();

        $this->eval(['--model' => 'claude-opus-4-1'])
            ->expectsOutputToContain('No price is known for the model claude-opus-4-1. Add it to Modules/Ai/config/prices.php before you run an eval with it.')
            ->assertFailed();

        SupportRequestTriageAgent::assertNeverPrompted();
        $this->assertSame(0, EvalRun::query()->count());
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['-1'])]
    #[TestWith(['ten'])]
    public function a_cost_limit_that_is_not_a_number_above_zero_fails_and_makes_no_request(string $maxCost): void
    {
        $this->agentAnswersFromTheDataset();

        $this->eval(['--max-cost' => $maxCost])
            ->expectsOutputToContain('The cost limit must be a number of USD above zero.')
            ->assertFailed();

        SupportRequestTriageAgent::assertNeverPrompted();
    }

    #[Test]
    public function it_stores_the_cost_of_the_run_and_of_each_case_from_the_tokens_and_the_prices_of_the_model(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset(inputTokens: 2300, outputTokens: 100);

        $this->runEval()
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6d  %6d  %8s', 'demo-01', 'ok', 'ok', 'ok', 'ok', 'ok', 2300, 100, '$0.0056'))
            ->expectsOutputToContain(sprintf('Cost: $%s.', number_format($count * 0.0056, 4)))
            ->expectsOutputToContain(sprintf('Real cost: $%s.', number_format($count * 0.0056, 4)))
            ->assertSuccessful();

        $run = EvalRun::query()->sole();
        $this->assertSame(EvalRunStatus::Completed, $run->status);
        $this->assertEqualsWithDelta($count * 0.0056, $run->cost_usd, 0.000001);
        $this->assertEqualsWithDelta(0.0056, $run->caseResults()->where('case_id', 'demo-01')->sole()->cost_usd, 0.000001);
    }

    #[Test]
    public function a_run_stops_before_the_next_request_when_its_cost_reaches_the_limit_and_is_stored_with_that_status(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset(inputTokens: 2300, outputTokens: 100);

        $this->runEval(['--max-cost' => '0.02'])
            ->expectsOutputToContain(sprintf('Stopped at the cost limit: $0.0224 after 4 of %d cases. The score covers the cases that ran.', $count))
            ->expectsOutputToContain('Cases: 4. Answered: 4. Passed: 4 (100.0%). Not valid: 0. Provider errors: 0.')
            ->expectsOutputToContain('Cost: $0.0224.')
            ->expectsOutputToContain('model claude-sonnet-5-5, stopped at the cost limit. Read it with ai:eval:show ')
            ->assertFailed();

        SupportRequestTriageAgent::assertPromptedTimes(4);

        $run = EvalRun::query()->sole();
        $this->assertSame(EvalRunStatus::StoppedAtLimit, $run->status);
        $this->assertSame([4, 4, 4], [$run->cases, $run->answered, $run->passed]);
        $this->assertEqualsWithDelta(0.0224, $run->cost_usd, 0.000001);
        $this->assertSame(4, $run->caseResults()->count());
    }

    #[Test]
    public function a_case_with_an_error_of_the_ai_provider_costs_nothing(): void
    {
        $this->agentAnswersFromTheDataset(['demo-02' => fn () => throw ProviderOverloadedException::forProvider('anthropic')], inputTokens: 2300, outputTokens: 100);

        $this->runEval(['--limit' => '2'])->assertFailed();

        $run = EvalRun::query()->sole();
        $this->assertEqualsWithDelta(0.0056, $run->cost_usd, 0.000001);
        $this->assertEqualsWithDelta(0.0, EvalCaseResult::query()->where('case_id', 'demo-02')->sole()->cost_usd, 0.000001);
    }

    /**
     * Fakes the triage agent with a model that writes the expected values of each case. A change for one case
     * is an array that replaces keys of its answer, or a closure that throws the exception of the AI provider.
     *
     * A plain array gives zero tokens. With tokens, each answer is a response of the SDK with that usage, so a
     * test of the cost has tokens to multiply.
     *
     * @param  array<string, array<string, mixed>|Closure>  $changes  by case id
     */
    private function agentAnswersFromTheDataset(array $changes = [], int $inputTokens = 0, int $outputTokens = 0): void
    {
        $cases = (new TriageEval)->dataset()->cases;

        SupportRequestTriageAgent::fake(function (string $prompt, mixed $attachments, mixed $provider, string $model) use ($cases, $changes, $inputTokens, $outputTokens): array|StructuredTextResponse {
            foreach ($cases as $case) {
                if (! str_contains($prompt, (string) $case->input['text'])) {
                    continue;
                }

                $change = $changes[$case->id] ?? [];

                if ($change instanceof Closure) {
                    return $change();
                }

                $answer = [
                    'category' => $case->expected['category'],
                    'priority' => $case->expected['priority'],
                    'language' => $case->expected['language'] ?? 'en',
                    'summary' => 'What occurred, and what the writer asks for.',
                    'is_safety_report' => $case->expected['is_safety_report'],
                    'amounts' => array_map(
                        fn (int $value): array => ['value' => $value, 'currency' => null, 'label' => 'other'],
                        $case->expected['amounts'] ?? [],
                    ),
                    ...$change,
                ];

                if ($inputTokens === 0 && $outputTokens === 0) {
                    return $answer;
                }

                return new StructuredTextResponse($answer, (string) json_encode($answer), new TextUsage($inputTokens, $outputTokens), new Meta('anthropic', $model));
            }

            $this->fail('The prompt has the text of no case.');
        });
    }

    /**
     * Runs the eval and answers yes to its question.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function runEval(array $parameters = []): PendingCommand
    {
        return $this->eval($parameters)->expectsConfirmation('Are you sure you want to run this command?', 'yes');
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function eval(array $parameters = []): PendingCommand
    {
        $command = $this->artisan('ai:eval', ['eval' => 'triage', ...$parameters]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
