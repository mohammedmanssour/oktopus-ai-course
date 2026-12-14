<?php

namespace Tests\Unit\Architecture;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * Every agent has a MaxTokens attribute and a Timeout attribute, and its timeout is below the time limit of a request.
 *
 * Without MaxTokens, the SDK lets the model write as much as the AI provider permits, and the app pays for it.
 * Without Timeout, the SDK waits 60 seconds: PHP stops the request first, and the user gets a 500.
 */
class AgentsHaveAnOutputLimitAndATimeoutTest extends TestCase
{
    use FindsAgents;

    #[Test]
    public function every_agent_has_an_output_limit_and_a_timeout_below_the_time_limit_of_a_request(): void
    {
        $root = dirname(__DIR__, 3);

        $violations = [
            ...$this->agentsWithoutLimitsIn($root.'/app'),
            ...$this->agentsWithoutLimitsIn($root.'/Modules'),
        ];

        $this->assertSame([], $violations, 'Give each agent #[MaxTokens] and #[Timeout], with a timeout below octane.max_execution_time.');
    }

    #[Test]
    public function an_agent_without_a_limit_is_caught(): void
    {
        $violations = $this->agentsWithoutLimitsIn(dirname(__DIR__, 2).'/Fixtures/Architecture/Agents');

        sort($violations);

        $this->assertSame([
            'Tests\Fixtures\Architecture\Agents\AgentWithSlowTimeout: the timeout of 30 seconds is not below the time limit of a request (30 seconds)',
            'Tests\Fixtures\Architecture\Agents\AgentWithoutOutputLimit: no MaxTokens attribute',
            'Tests\Fixtures\Architecture\Agents\AgentWithoutTimeout: no Timeout attribute',
        ], $violations);
    }

    /**
     * @return list<string>
     */
    private function agentsWithoutLimitsIn(string $directory): array
    {
        $requestTimeLimit = (int) config('octane.max_execution_time');
        $violations = [];

        foreach ($this->agentsIn($directory) as $class) {
            $agent = new ReflectionClass($class);

            if ($agent->getAttributes(MaxTokens::class) === []) {
                $violations[] = "{$class}: no MaxTokens attribute";
            }

            $timeout = $agent->getAttributes(Timeout::class);

            if ($timeout === []) {
                $violations[] = "{$class}: no Timeout attribute";
            } elseif ($timeout[0]->newInstance()->value >= $requestTimeLimit) {
                $violations[] = "{$class}: the timeout of {$timeout[0]->newInstance()->value} seconds is not below the time limit of a request ({$requestTimeLimit} seconds)";
            }
        }

        return $violations;
    }
}
