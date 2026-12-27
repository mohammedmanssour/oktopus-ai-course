<?php

namespace Modules\Ai\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Models\EvalCaseResult;
use Modules\Ai\Models\EvalRun;
use Modules\Ai\Tests\Support\GroupedEval;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The command with a dataset that has groups, and with an eval of an embedding model: GroupedEval, whose five cases
 * give their own answers and tokens. One case of the group `first` fails.
 */
class EvalCommandGroupsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(EvalRegistry::class)->register(GroupedEval::class);
    }

    #[Test]
    public function the_run_ends_with_the_score_of_each_group_and_stores_the_group_of_each_case(): void
    {
        $this->runEval()
            ->expectsOutputToContain('Cases: 5. Answered: 5. Passed: 4 (80.0%). Not valid: 0. Provider errors: 0.')
            ->expectsOutputToContain('Scores of each group:')
            ->expectsOutputToContain('  first: 2 cases. Passed: 1/2 (50.0%). letter: 1/2 (50.0%).')
            ->expectsOutputToContain('  second: 3 cases. Passed: 3/3 (100.0%). letter: 3/3 (100.0%).')
            ->assertSuccessful();

        $run = EvalRun::query()->sole();
        $this->assertSame(
            ['first-1' => 'first', 'first-2' => 'first', 'second-1' => 'second', 'second-2' => 'second', 'second-3' => 'second'],
            $run->caseResults()->orderBy('id')->pluck('group', 'case_id')->all(),
        );
    }

    #[Test]
    public function an_eval_with_metrics_prints_them_for_the_run_and_for_each_group_that_has_them(): void
    {
        $this->runEval()
            ->expectsOutputToContain('  first: 2 cases. Passed: 1/2 (50.0%). letter: 1/2 (50.0%). recall_at_5: 1/2 (50.0%). mrr: 0.550.')
            ->expectsOutputToContain('recall_at_5: 1/2 (50.0%). mrr: 0.550.')
            ->doesntExpectOutputToContain('letter: 3/3 (100.0%). recall_at_5')
            ->assertSuccessful();
    }

    #[Test]
    public function a_group_with_no_metric_has_no_line_of_the_metrics(): void
    {
        $this->runEval(['--group' => 'second'])
            ->doesntExpectOutputToContain('recall_at_5')
            ->assertSuccessful();
    }

    #[Test]
    public function the_group_option_runs_the_cases_of_one_group_only(): void
    {
        $this->runEval(['--group' => 'second'])
            ->expectsOutputToContain('Cases: 3. Answered: 3. Passed: 3 (100.0%).')
            ->expectsOutputToContain('  second: 3 cases. Passed: 3/3 (100.0%). letter: 3/3 (100.0%).')
            ->doesntExpectOutputToContain('  first: ')
            ->assertSuccessful();

        $this->assertSame(['second-1', 'second-2', 'second-3'], EvalCaseResult::query()->orderBy('id')->pluck('case_id')->all());
    }

    #[Test]
    public function the_limit_takes_the_first_cases_of_the_group(): void
    {
        $this->runEval(['--group' => 'second', '--limit' => '2'])
            ->expectsOutputToContain('Cases: 2. Answered: 2. Passed: 2 (100.0%).')
            ->assertSuccessful();

        $this->assertSame(['second-1', 'second-2'], EvalCaseResult::query()->orderBy('id')->pluck('case_id')->all());
    }

    #[Test]
    public function a_group_that_the_dataset_does_not_have_fails_names_the_groups_and_stores_nothing(): void
    {
        $this->eval(['--group' => 'third'])
            ->expectsOutputToContain('The dataset of grouped has no group third. The groups: first, second.')
            ->assertFailed();

        $this->assertSame(0, EvalRun::query()->count());
    }

    #[Test]
    public function a_dataset_with_no_groups_says_so_and_a_run_of_it_has_no_line_of_the_groups(): void
    {
        $this->eval(['eval' => 'triage', '--group' => 'answered'])
            ->expectsOutputToContain('The dataset of triage has no group answered. Its cases have no group.')
            ->assertFailed();
    }

    #[Test]
    public function an_embedding_model_has_one_price_and_the_cost_of_a_case_is_its_input_tokens_at_that_price(): void
    {
        $this->eval()
            ->expectsOutputToContain('Model: voyage-4, an embedding model. For one million input tokens: $0.06 (price read on 2026-12-22). It has no output tokens and no prompt cache.')
            ->expectsOutputToContain(strtoupper('This makes 5 requests to the AI provider at most.'))
            ->expectsConfirmation('Are you sure you want to run this command?', 'yes')
            ->expectsOutputToContain('Input tokens: 100. Output tokens: 0. Duration: ')
            ->assertSuccessful();

        $run = EvalRun::query()->sole();
        $this->assertEqualsWithDelta(100 * 0.06 / 1_000_000, $run->cost_usd, 1e-9);
        $this->assertEqualsWithDelta(50 * 0.06 / 1_000_000, $run->caseResults()->where('case_id', 'second-3')->sole()->cost_usd, 1e-9);
    }

    #[Test]
    public function an_embedding_model_without_a_price_fails_before_the_question(): void
    {
        $this->eval(['--model' => 'voyage-4-lite'])
            ->expectsOutputToContain('No price is known for the model voyage-4-lite. Add it to Modules/Ai/config/prices.php before you run an eval with it.')
            ->assertFailed();

        $this->assertSame(0, EvalRun::query()->count());
    }

    #[Test]
    public function the_estimate_of_an_embedding_model_uses_its_one_price(): void
    {
        $last = EvalRun::factory()->create(['eval' => 'grouped', 'input_tokens' => 1000, 'output_tokens' => 0, 'cache_read_tokens' => null, 'cache_write_tokens' => null, 'answered' => 5]);

        $this->eval()
            ->expectsOutputToContain(sprintf('Estimated cost: $0.0001 for 5 cases, from the mean tokens of run %d (200 input and 0 output tokens for each case).', $last->id))
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();
    }

    /**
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
        $command = $this->artisan('ai:eval', ['eval' => 'grouped', ...$parameters]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
