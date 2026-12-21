<?php

namespace Modules\Ai\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Models\ContextStep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContextShowCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string Run = '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10';

    private const string StepFormat = '%4s  %-12s  %7s  %7s  %7s  %6s  %6s  %-40s  %s';

    #[Test]
    public function it_prints_each_step_and_the_estimated_tokens_of_each_part_in_each_step_and_in_the_run(): void
    {
        Carbon::setTestNow('2026-12-18 10:38:09');
        $this->twoSteps();

        $this->command('ai:context:show', ['invocation' => self::Run])
            ->expectsOutputToContain('Run '.self::Run.': SupportAgent, user none, model claude-sonnet-5-5, 2026-12-18 10:38:09.')
            ->expectsOutputToContain('Steps: 2. Input tokens: 19,209. Output tokens: 434. Time: 5.9 s.')
            ->expectsOutputToContain('Prompt cache: 4,572 input tokens read, 14,629 written. Cache rate: 23.8%.')
            ->expectsOutputToContain(sprintf(self::StepFormat, '1', 'tool_calls', '4,576', '0', '4,572', '254', '3.1 s', 'LookupTrip, ListTrips, LookupPayments', 'ListTrips'))
            ->expectsOutputToContain(sprintf(self::StepFormat, '2', 'stop', '14,633', '4,572', '10,057', '180', '2.8 s', 'LookupTrip, ListTrips, LookupPayments', '-'))
            ->expectsOutputToContain(sprintf('%-26s  %8s  %8s  %8s  %6s', 'Part', 'Step 1', 'Step 2', 'Run', 'Share'))
            ->expectsOutputToContain(sprintf('%-26s  %8s  %8s  %8s  %6s', 'tool results: ListTrips', '0', '9,083', '9,083', '47.3%'))
            ->expectsOutputToContain(sprintf('%-26s  %8s  %8s  %8s  %6s', 'instructions', '3,645', '4,396', '8,041', '41.9%'))
            ->expectsOutputToContain(sprintf('%-26s  %8s  %8s  %8s  %6s', 'Total', '4,576', '14,633', '19,209', '100.0%'))
            ->expectsOutputToContain('The total of a step is the real input of the AI provider.')
            ->doesntExpectOutputToContain('output schema')
            ->assertSuccessful();
    }

    #[Test]
    public function with_characters_it_prints_the_characters_that_the_inspector_measured(): void
    {
        $this->twoSteps();

        $this->command('ai:context:show', ['invocation' => self::Run, '--characters' => true])
            ->expectsOutputToContain('Characters of each part of the context:')
            ->expectsOutputToContain(sprintf('%-26s  %8s  %8s  %8s  %6s', 'instructions', '9,400', '9,400', '18,800', '43.6%'))
            ->expectsOutputToContain(sprintf('%-26s  %8s  %8s  %8s  %6s', 'tool results: ListTrips', '0', '19,424', '19,424', '45.1%'))
            ->doesntExpectOutputToContain('The total of a step is the real input')
            ->assertSuccessful();
    }

    #[Test]
    public function a_step_that_failed_shows_the_class_of_the_exception(): void
    {
        ContextStep::factory()->create(['invocation_id' => self::Run]);
        ContextStep::factory()->failed()->create(['invocation_id' => self::Run, 'step' => 2]);

        $this->command('ai:context:show', ['invocation' => self::Run])
            ->expectsOutputToContain(sprintf(self::StepFormat, '2', 'ERROR', '0', '-', '-', '0', '3.1 s', 'LookupTrip, ListTrips, LookupPayments', 'Laravel\Ai\Exceptions\ProviderConnectionException'))
            ->assertSuccessful();
    }

    #[Test]
    public function an_unknown_run_and_an_id_that_is_not_a_uuid_are_errors(): void
    {
        $this->command('ai:context:show', ['invocation' => '019b2f61-0000-7000-8000-000000000009'])
            ->expectsOutputToContain('The context inspector has no run with the id 019b2f61-0000-7000-8000-000000000009.')
            ->assertFailed();

        $this->command('ai:context:show', ['invocation' => 'not-a-run'])
            ->expectsOutputToContain('The context inspector has no run with the id not-a-run. The command ai:context:runs lists the newest runs.')
            ->assertFailed();
    }

    /**
     * Two steps of one run: the first calls ListTrips, and the second answers with the page in its context.
     */
    private function twoSteps(): void
    {
        ContextStep::factory()->create(['invocation_id' => self::Run, 'cache_write_tokens' => 4572]);
        ContextStep::factory()->create([
            'invocation_id' => self::Run,
            'step' => 2,
            'cache_read_tokens' => 4572,
            'cache_write_tokens' => 10057,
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
                'tool_results' => ['ListTrips' => 19424],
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
