<?php

namespace Modules\Ai\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Models\ContextStep;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContextRunsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string Format = '%-36s  %-16s  %-26s  %-18s  %5s  %5s  %8s  %6s  %7s  %7s  %s';

    private const string SetFormat = '%-18s  %4s  %10s  %10s  %6s  %16s';

    #[Test]
    public function it_lists_the_newest_runs_first_with_the_sums_and_the_largest_part(): void
    {
        $user = User::factory()->create();
        Carbon::setTestNow('2026-12-18 10:38:00');
        $this->storeRun('019b2f61-0000-7000-8000-000000000001', $user->id, stepTwoResults: 19424);
        Carbon::setTestNow('2026-12-18 10:40:00');
        $this->storeRun('019b2f61-0000-7000-8000-000000000002', null, stepTwoResults: 0);

        $this->command('ai:context:runs')
            ->expectsOutputToContain(sprintf(self::Format, 'Run', 'Date', 'Agent', 'Tool set', 'User', 'Steps', 'Input', 'Cached', 'Output', 'Time', 'Largest part'))
            ->expectsOutputToContain(sprintf(self::Format, '019b2f61-0000-7000-8000-000000000002', '2026-12-18 10:40', 'SupportAgent', '-', '-', '2', '19,209', '23.8%', '434', '5.9 s', 'instructions (79.3%)'))
            ->expectsOutputToContain(sprintf(self::Format, '019b2f61-0000-7000-8000-000000000001', '2026-12-18 10:38', 'SupportAgent', '-', (string) $user->id, '2', '19,209', '23.8%', '434', '5.9 s', 'tool results: ListTrips (47.3%)'))
            ->assertSuccessful();
    }

    #[Test]
    public function it_names_the_tool_set_of_each_run_and_gives_the_mean_cost_of_each_set(): void
    {
        $this->storeRun('019b2f61-0000-7000-8000-000000000001', null, set: ['user-app', 'answer']);
        $this->storeRun('019b2f61-0000-7000-8000-000000000002', null, set: ['user-app', 'answer'], stepTwoResults: 0);
        $this->storeRun('019b2f61-0000-7000-8000-000000000003', null, set: ['driver-app', 'draft']);

        $this->command('ai:context:runs')
            ->expectsOutputToContain(sprintf(self::Format, '019b2f61-0000-7000-8000-000000000003', now()->format('Y-m-d H:i'), 'SupportAgent', 'driver-app/draft', '-', '2', '19,209', '23.8%', '434', '5.9 s', 'tool results: ListTrips (47.3%)'))
            ->expectsOutputToContain('The tool sets of these runs:')
            ->expectsOutputToContain(sprintf(self::SetFormat, 'Tool set', 'Runs', 'Steps', 'Input', 'Cached', 'Tool definitions'))
            ->expectsOutputToContain(sprintf(self::SetFormat, 'driver-app/draft', '1', '2.0', '19,209', '23.8%', '898'))
            ->expectsOutputToContain(sprintf(self::SetFormat, 'user-app/answer', '2', '2.0', '19,209', '23.8%', '1,300'))
            ->assertSuccessful();
    }

    #[Test]
    public function it_filters_by_user_and_limits_the_count(): void
    {
        $user = User::factory()->create();
        $this->storeRun('019b2f61-0000-7000-8000-000000000001', $user->id);
        $this->storeRun('019b2f61-0000-7000-8000-000000000002', null);
        $this->storeRun('019b2f61-0000-7000-8000-000000000003', $user->id);

        $this->command('ai:context:runs', ['--user' => $user->id, '--last' => 1])
            ->expectsOutputToContain('019b2f61-0000-7000-8000-000000000003')
            ->doesntExpectOutputToContain('019b2f61-0000-7000-8000-000000000001')
            ->doesntExpectOutputToContain('019b2f61-0000-7000-8000-000000000002')
            ->assertSuccessful();
    }

    #[Test]
    public function a_run_with_a_failed_step_has_a_mark(): void
    {
        ContextStep::factory()->create();
        ContextStep::factory()->failed()->create(['step' => 2]);

        $this->command('ai:context:runs')
            ->expectsOutputToContain(sprintf(self::Format, '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10', now()->format('Y-m-d H:i'), 'SupportAgent', '-', '-', '2!', '4,576', '0.0%', '254', '6.2 s', 'instructions (79.7%)'))
            ->expectsOutputToContain('A ! after the steps marks a run with a failed step.')
            ->assertSuccessful();
    }

    #[Test]
    public function without_rows_it_says_so(): void
    {
        $this->command('ai:context:runs')
            ->expectsOutputToContain('The context inspector has no run.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_count_or_a_user_that_is_not_a_number_is_an_error(): void
    {
        $this->command('ai:context:runs', ['--last' => 'all'])
            ->expectsOutputToContain('The number of runs must be a number above zero.')
            ->assertFailed();

        $this->command('ai:context:runs', ['--user' => 'omar@oktopus.test'])
            ->expectsOutputToContain('The user must be the id of a user: a number above zero.')
            ->assertFailed();
    }

    /**
     * @param  array{string, string}|array{null, null}  $set  the channel and the task of the run
     */
    private function storeRun(string $id, ?int $userId, int $stepTwoResults = 19424, array $set = [null, null]): void
    {
        ContextStep::factory()->create(['invocation_id' => $id, 'user_id' => $userId, 'channel' => $set[0], 'task' => $set[1]]);
        ContextStep::factory()->create([
            'invocation_id' => $id,
            'user_id' => $userId,
            'channel' => $set[0],
            'task' => $set[1],
            'step' => 2,
            'cache_read_tokens' => 4572,
            'finish_reason' => 'stop',
            'input_tokens' => 14633,
            'output_tokens' => 180,
            'duration_ms' => 2821,
            'tool_calls' => [],
            'sizes' => [
                'instructions' => 9400,
                'tool_definitions' => 2100,
                'output_schema' => 0,
                'user_messages' => 300,
                'assistant_messages' => 68,
                'tool_results' => $stepTwoResults === 0 ? [] : ['ListTrips' => $stepTwoResults],
            ],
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
