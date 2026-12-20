<?php

namespace Modules\Ai\Tests\Unit\Models;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Models\ContextStep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContextStepTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_prune_removes_the_rows_older_than_the_days_that_the_inspector_keeps(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $old = ContextStep::factory()->create();
        Carbon::setTestNow('2026-12-04 11:00:00');
        $kept = ContextStep::factory()->create();
        Carbon::setTestNow('2026-12-18 10:00:00');

        $this->command('model:prune', ['--model' => [ContextStep::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($kept);
    }

    #[Test]
    public function the_period_is_a_configuration_value(): void
    {
        config(['inspector.keep_days' => 1]);
        Carbon::setTestNow('2026-12-16 09:00:00');
        $old = ContextStep::factory()->create();
        Carbon::setTestNow('2026-12-18 10:00:00');

        $this->command('model:prune', ['--model' => [ContextStep::class]])->assertSuccessful();

        $this->assertModelMissing($old);
    }

    #[Test]
    public function the_scheduler_prunes_the_rows_each_day(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'model:prune') && str_contains((string) $event->command, 'ContextStep'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()?->expression);
    }

    #[Test]
    public function the_estimated_tokens_of_a_row_add_up_to_its_input_tokens(): void
    {
        $step = ContextStep::factory()->make();

        $this->assertSame(['instructions' => 3645, 'tool definitions' => 815, 'output schema' => 0, 'user messages' => 116, 'assistant messages' => 0, 'history: messages' => 0, 'history: tool results' => 0, 'history: summary' => 0], $step->estimatedTokens());
        $this->assertSame(4576, array_sum($step->estimatedTokens()));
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
