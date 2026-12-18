<?php

namespace Tests\Unit\Architecture;

use Laravel\Ai\Contracts\HasMiddleware;
use Modules\Ai\Middleware\InspectContext;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * Every agent has the context inspector as its last middleware (ADR 0018).
 *
 * Without it, the steps of the agent have no row, and nobody can say which part of its context costs the tokens.
 * Before another middleware, it records a step that the AI provider never got: AnswerOnTheLastStep changes the
 * instructions and the tools of the last step.
 */
class AgentsAreInspectedTest extends TestCase
{
    use FindsAgents;

    #[Test]
    public function every_agent_has_the_context_inspector_as_its_last_middleware(): void
    {
        $root = dirname(__DIR__, 3);

        $violations = [
            ...$this->agentsWithoutInspectorIn($root.'/app'),
            ...$this->agentsWithoutInspectorIn($root.'/Modules'),
        ];

        $this->assertSame([], $violations, 'Give each agent HasMiddleware, with new InspectContext(self::class, ...) as the last item of middleware().');
    }

    #[Test]
    public function an_agent_without_the_inspector_or_with_the_inspector_before_another_middleware_is_caught(): void
    {
        $violations = $this->agentsWithoutInspectorIn(dirname(__DIR__, 2).'/Fixtures/Architecture/AgentsWithMiddleware');

        sort($violations);

        $this->assertSame([
            'Tests\Fixtures\Architecture\AgentsWithMiddleware\AgentWithInspectorFirst: the last middleware is not InspectContext',
            'Tests\Fixtures\Architecture\AgentsWithMiddleware\AgentWithoutMiddleware: no middleware',
        ], $violations);
    }

    /**
     * @return list<string>
     */
    private function agentsWithoutInspectorIn(string $directory): array
    {
        $violations = [];

        foreach ($this->agentsIn($directory) as $class) {
            $agent = new ReflectionClass($class);

            if (! $agent->implementsInterface(HasMiddleware::class)) {
                $violations[] = "{$class}: no middleware";

                continue;
            }

            /** @var HasMiddleware $instance */
            $instance = $agent->newInstance();
            $middleware = $instance->middleware();

            if (! end($middleware) instanceof InspectContext) {
                $violations[] = "{$class}: the last middleware is not InspectContext";
            }
        }

        return $violations;
    }
}
