<?php

namespace Tests\Unit\Architecture;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\HasTools;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * Every agent with tools names its step limit with a MaxSteps attribute (ADR 0015).
 *
 * Without it, the SDK takes 1.5 times the count of tools: a limit that nobody selected, and that changes when a
 * tool is added. The reason for the number is in the comment of the agent. An agent without tools has one step.
 */
class AgentsWithToolsHaveAStepLimitTest extends TestCase
{
    use FindsAgents;

    #[Test]
    public function every_agent_with_tools_has_a_step_limit(): void
    {
        $root = dirname(__DIR__, 3);

        $violations = [
            ...$this->agentsWithoutStepLimitIn($root.'/app'),
            ...$this->agentsWithoutStepLimitIn($root.'/Modules'),
        ];

        $this->assertSame([], $violations, 'Give each agent with tools #[MaxSteps], with the reason for the number in the comment of the class.');
    }

    #[Test]
    public function an_agent_with_tools_without_a_step_limit_is_caught(): void
    {
        $violations = $this->agentsWithoutStepLimitIn(dirname(__DIR__, 2).'/Fixtures/Architecture/AgentsWithTools');

        $this->assertSame([
            'Tests\Fixtures\Architecture\AgentsWithTools\AgentWithToolsWithoutStepLimit: tools and no MaxSteps attribute',
        ], $violations);
    }

    /**
     * @return list<string>
     */
    private function agentsWithoutStepLimitIn(string $directory): array
    {
        $violations = [];

        foreach ($this->agentsIn($directory) as $class) {
            $agent = new ReflectionClass($class);

            if ($agent->implementsInterface(HasTools::class) && $agent->getAttributes(MaxSteps::class) === []) {
                $violations[] = "{$class}: tools and no MaxSteps attribute";
            }
        }

        return $violations;
    }
}
