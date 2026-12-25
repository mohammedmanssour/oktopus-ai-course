<?php

namespace Tests\Unit\Architecture;

use Modules\Support\Tools\FindHelpArticles;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Tests\TestCase;

/**
 * Every tool of an agent takes the user whose data it reads in its constructor (ADR 0014).
 *
 * The model writes the arguments of a tool call, and an argument is not a credential. A tool that has no user
 * reads the data of every user, or reads auth()->user(), who is an admin in the draft flow. The test checks the
 * constructor; the test of each tool checks the query.
 *
 * A tool that reads no data of a user starts at the channel of the run (ADR 0042): the search tool of the help
 * articles reads content that each user of one app can read, and its audience comes from the channel. Such a tool is
 * on the list of this test. A new tool goes on the list only when it reads no row of a user.
 */
class ToolsStartAtTheUserTest extends TestCase
{
    use FindsTools;

    /** The tools that read no data of a user. Each one takes the channel in its constructor. */
    private const array StartAtTheChannel = [FindHelpArticles::class];

    #[Test]
    public function every_tool_takes_the_user_in_its_constructor(): void
    {
        $root = dirname(__DIR__, 3);

        $violations = [
            ...$this->toolsWithoutUserIn($root.'/app'),
            ...$this->toolsWithoutUserIn($root.'/Modules'),
        ];

        $this->assertSame([], $violations, 'Give each tool a constructor parameter of the type User, and start its query at that user. A tool that reads no data of a user takes the Channel, and goes on the list.');
    }

    #[Test]
    public function a_tool_without_a_user_is_caught(): void
    {
        $violations = $this->toolsWithoutUserIn(dirname(__DIR__, 2).'/Fixtures/Architecture/Tools');

        $this->assertEqualsCanonicalizing([
            'Tests\Fixtures\Architecture\Tools\SearchToolWithoutUser: no constructor parameter of the type '.User::class,
            'Tests\Fixtures\Architecture\Tools\ToolWithoutUser: no constructor parameter of the type '.User::class,
        ], $violations);
    }

    #[Test]
    public function a_tool_that_starts_at_the_channel_takes_the_channel_and_no_user(): void
    {
        foreach (self::StartAtTheChannel as $class) {
            $types = array_map(
                fn (ReflectionParameter $parameter): ?string => $parameter->getType() instanceof ReflectionNamedType ? $parameter->getType()->getName() : null,
                (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [],
            );

            $this->assertContains(Channel::class, $types, "{$class} is on the list and does not take the channel.");
            $this->assertNotContains(User::class, $types, "{$class} takes a user: remove it from the list.");
        }
    }

    /**
     * @return list<string>
     */
    private function toolsWithoutUserIn(string $directory): array
    {
        $violations = [];

        foreach ($this->toolsIn($directory) as $class) {
            if (in_array($class, self::StartAtTheChannel, true)) {
                continue;
            }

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
