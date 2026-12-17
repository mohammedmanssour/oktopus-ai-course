<?php

namespace Tests\Unit;

use Laravel\Ai\Attributes\Timeout;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Agents\SupportAgent;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * The numbers of the AI queue depend on each other (ADR 0016): the worst run of an agent, the timeout of the
 * workers, and `retry_after` of the connection. A change of one number must not break the order of the three.
 */
class AiQueueConfigTest extends TestCase
{
    #[Test]
    public function the_timeout_of_the_workers_is_above_the_worst_run_of_the_agent(): void
    {
        $stepTimeout = (new ReflectionClass(SupportAgent::class))->getAttributes(Timeout::class)[0]->newInstance()->value;

        $this->assertGreaterThan(SupportAgent::MaxSteps * $stepTimeout, config('horizon.defaults.supervisor-ai.timeout'));
    }

    #[Test]
    public function retry_after_is_above_the_timeout_of_the_workers_so_no_run_starts_two_times(): void
    {
        $this->assertGreaterThan(
            config('horizon.defaults.supervisor-ai.timeout'),
            config('queue.connections.'.AiQueue::Connection.'.retry_after'),
        );
    }

    #[Test]
    public function a_queued_ai_run_has_one_try(): void
    {
        $this->assertSame(1, config('horizon.defaults.supervisor-ai.tries'));
    }

    #[Test]
    public function the_workers_read_the_queue_and_the_connection_that_the_code_names(): void
    {
        $this->assertSame(AiQueue::Connection, config('horizon.defaults.supervisor-ai.connection'));
        $this->assertSame([AiQueue::Queue], config('horizon.defaults.supervisor-ai.queue'));
        $this->assertSame(AiQueue::Queue, config('queue.connections.'.AiQueue::Connection.'.queue'));
    }

    #[Test]
    public function each_environment_limits_the_ai_runs_at_the_same_moment(): void
    {
        $this->assertSame(3, config('horizon.environments.local.supervisor-ai.maxProcesses'));
        $this->assertSame(5, config('horizon.environments.production.supervisor-ai.maxProcesses'));
    }
}
