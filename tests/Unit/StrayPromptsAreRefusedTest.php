<?php

namespace Tests\Unit;

use Laravel\Ai\Contracts\Agent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The default fake of TestCase refuses a prompt that no test gave an answer for, before any request.
 */
class StrayPromptsAreRefusedTest extends TestCase
{
    /**
     * @param  class-string<Agent>  $agent
     */
    #[Test]
    #[DataProvider('agents')]
    public function a_prompt_without_a_fake_response_is_refused_with_the_prompt_in_the_error(string $agent): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Attempted prompt [Why is my fare higher?] without a fake agent response.');

        (new $agent)->prompt('Why is my fare higher?');
    }

    /**
     * @return array<string, array{class-string<Agent>}>
     */
    public static function agents(): array
    {
        $cases = [];

        foreach (self::Agents as $agent) {
            $cases[class_basename($agent)] = [$agent];
        }

        return $cases;
    }
}
