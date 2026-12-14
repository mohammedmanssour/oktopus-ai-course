<?php

namespace Modules\Ai\Tests\Feature\Console;

use Closure;
use Illuminate\Testing\PendingCommand;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Ai\Evals\EvalCase;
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
    #[Test]
    public function it_runs_each_case_of_the_dataset_and_shows_the_score_of_each_field(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset();

        $this->runEval()
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6s  %6s', 'Case', 'category', 'priority', 'language', 'is_safety_report', 'amounts', 'Input', 'Output'))
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6d  %6d', 'demo-01', 'ok', 'ok', 'ok', 'ok', 'ok', 0, 0))
            ->expectsOutputToContain("Cases: {$count}. Answered: {$count}. Passed: {$count} (100.0%). Not valid: 0. Provider errors: 0.")
            ->expectsOutputToContain("category: {$count}/{$count} (100.0%). priority: {$count}/{$count} (100.0%).")
            ->expectsOutputToContain('Input tokens: 0. Output tokens: 0. Duration: ')
            ->assertSuccessful();

        SupportRequestTriageAgent::assertPromptedTimes($count);
    }

    #[Test]
    public function a_wrong_value_is_a_failed_check_and_the_output_names_the_case_the_field_and_the_two_values(): void
    {
        $count = (new TriageEval)->dataset()->count();
        $this->agentAnswersFromTheDataset(['demo-05' => ['priority' => 'normal']]);

        $this->runEval()
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6d  %6d', 'demo-05', 'ok', 'FAIL', 'ok', 'ok', 'ok', 0, 0))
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
            ->expectsOutputToContain(sprintf('%-30s  %-8s  %-8s  %-8s  %-16s  %-7s  %6d  %6d', 'demo-03', 'ok', 'ok', 'ok', 'ok', '-', 0, 0))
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
            ->expectsOutputToContain('No eval has the name drafts. The evals: triage.')
            ->assertFailed();

        SupportRequestTriageAgent::assertNeverPrompted();
    }

    /**
     * Fakes the triage agent with a model that writes the expected values of each case. A change for one case
     * is an array that replaces keys of its answer, or a closure that throws the exception of the AI provider.
     *
     * @param  array<string, array<string, mixed>|Closure>  $changes  by case id
     */
    private function agentAnswersFromTheDataset(array $changes = []): void
    {
        $cases = (new TriageEval)->dataset()->cases;

        SupportRequestTriageAgent::fake(function (string $prompt) use ($cases, $changes): array {
            foreach ($cases as $case) {
                if (! str_contains($prompt, (string) $case->input['text'])) {
                    continue;
                }

                $change = $changes[$case->id] ?? [];

                if ($change instanceof Closure) {
                    return $change();
                }

                return [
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
