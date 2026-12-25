<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Every tool of an agent names the most characters of its result in the constant MaxResultCharacters (ADR 0019).
 *
 * A tool result is a part of the context of each later step of the run. A tool without a bound makes the steps
 * after it as large as the data of the user: a rider with 400 trips pays more for one question than a rider with
 * 4. The constant states the bound, and the test of each tool holds it: the largest result that the tool can
 * return is below it. The tool does not cut a longer result. Its limit and its pages keep the size.
 */
class ToolsHaveAMaximumResultSizeTest extends TestCase
{
    use FindsTools;

    #[Test]
    public function every_tool_names_the_most_characters_of_its_result(): void
    {
        $root = dirname(__DIR__, 3);

        $violations = [
            ...$this->toolsWithoutMaximumIn($root.'/app'),
            ...$this->toolsWithoutMaximumIn($root.'/Modules'),
        ];

        $this->assertSame([], $violations, 'Give each tool the constant MaxResultCharacters, and a test that its largest result is below it.');
    }

    #[Test]
    public function a_tool_without_a_maximum_is_caught(): void
    {
        $violations = $this->toolsWithoutMaximumIn(dirname(__DIR__, 2).'/Fixtures/Architecture/Tools');

        $this->assertEqualsCanonicalizing([
            'Tests\Fixtures\Architecture\Tools\SearchToolWithoutUser: no constant MaxResultCharacters of the type int above zero',
            'Tests\Fixtures\Architecture\Tools\ToolWithoutUser: no constant MaxResultCharacters of the type int above zero',
        ], $violations);
    }

    /**
     * @return list<string>
     */
    private function toolsWithoutMaximumIn(string $directory): array
    {
        $violations = [];

        foreach ($this->toolsIn($directory) as $class) {
            $value = defined($class.'::MaxResultCharacters')
                ? (new ReflectionClassConstant($class, 'MaxResultCharacters'))->getValue()
                : null;

            if (! is_int($value) || $value <= 0) {
                $violations[] = "{$class}: no constant MaxResultCharacters of the type int above zero";
            }
        }

        return $violations;
    }
}
