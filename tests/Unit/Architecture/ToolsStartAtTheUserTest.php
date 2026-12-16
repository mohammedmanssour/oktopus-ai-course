<?php

namespace Tests\Unit\Architecture;

use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * Every tool of an agent takes the user whose data it reads in its constructor (ADR 0014).
 *
 * The model writes the arguments of a tool call, and an argument is not a credential. A tool that has no user
 * reads the data of every user, or reads auth()->user(), who is an admin in the draft flow. The test checks the
 * constructor; the test of each tool checks the query.
 */
class ToolsStartAtTheUserTest extends TestCase
{
    use FindsTools;

    #[Test]
    public function every_tool_takes_the_user_in_its_constructor(): void
    {
        $root = dirname(__DIR__, 3);

        $violations = [
            ...$this->toolsWithoutUserIn($root.'/app'),
            ...$this->toolsWithoutUserIn($root.'/Modules'),
        ];

        $this->assertSame([], $violations, 'Give each tool a constructor parameter of the type User, and start its query at that user.');
    }

    #[Test]
    public function a_tool_without_a_user_is_caught(): void
    {
        $violations = $this->toolsWithoutUserIn(dirname(__DIR__, 2).'/Fixtures/Architecture/Tools');

        $this->assertSame([
            'Tests\Fixtures\Architecture\Tools\ToolWithoutUser: no constructor parameter of the type '.User::class,
        ], $violations);
    }

    /**
     * @return list<string>
     */
    private function toolsWithoutUserIn(string $directory): array
    {
        $violations = [];

        foreach ($this->toolsIn($directory) as $class) {
            $parameters = (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [];

            foreach ($parameters as $parameter) {
                $type = $parameter->getType();

                if ($type instanceof ReflectionNamedType && $type->getName() === User::class) {
                    continue 2;
                }
            }

            $violations[] = "{$class}: no constructor parameter of the type ".User::class;
        }

        return $violations;
    }
}
