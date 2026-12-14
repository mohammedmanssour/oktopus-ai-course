<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\TestCase as OktopusTestCase;

/**
 * Every agent is in the list TestCase::Agents, so each test gives it a fake that refuses a prompt without a
 * response.
 *
 * An agent that is not in the list reaches the HTTP client from a test that forgets the fake. The HTTP block of
 * TestCase stops it with an error that names a URL and not the agent, and a project without that block pays
 * the AI provider for the request.
 */
class AgentsAreFakedInTestsTest extends TestCase
{
    use FindsAgents;

    #[Test]
    public function every_agent_is_in_the_list_of_faked_agents(): void
    {
        $root = dirname(__DIR__, 3);

        $violations = [
            ...$this->agentsNotFakedIn($root.'/app'),
            ...$this->agentsNotFakedIn($root.'/Modules'),
        ];

        $this->assertSame([], $violations, 'Add each agent to Tests\TestCase::Agents, so that each test fakes it.');
    }

    #[Test]
    public function an_agent_that_is_not_in_the_list_is_caught(): void
    {
        $violations = $this->agentsNotFakedIn(dirname(__DIR__, 2).'/Fixtures/Architecture/Agents');

        sort($violations);

        $this->assertSame([
            'Tests\Fixtures\Architecture\Agents\AgentWithSlowTimeout: not in Tests\TestCase::Agents',
            'Tests\Fixtures\Architecture\Agents\AgentWithoutOutputLimit: not in Tests\TestCase::Agents',
            'Tests\Fixtures\Architecture\Agents\AgentWithoutTimeout: not in Tests\TestCase::Agents',
        ], $violations);
    }

    /**
     * @return list<string>
     */
    private function agentsNotFakedIn(string $directory): array
    {
        $violations = [];

        foreach ($this->agentsIn($directory) as $class) {
            if (! in_array($class, OktopusTestCase::Agents, true)) {
                $violations[] = "{$class}: not in Tests\\TestCase::Agents";
            }
        }

        return $violations;
    }
}
