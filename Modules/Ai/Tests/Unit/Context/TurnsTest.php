<?php

namespace Modules\Ai\Tests\Unit\Context;

use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Modules\Ai\Context\SummaryMessage;
use Modules\Ai\Context\Turns;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TurnsTest extends TestCase
{
    #[Test]
    public function a_turn_starts_at_each_message_of_the_user_and_has_its_tool_calls_and_results(): void
    {
        $first = new UserMessage('How much did I pay in total?');
        $call = new AssistantMessage('', new Collection([new ToolCall('call-1', 'ListTrips', [])]));
        $result = new ToolResultMessage(new Collection([new ToolResult('call-1', 'ListTrips', [], '37 trips')]));
        $answer = new AssistantMessage('You paid 1992.91 AED.');
        $second = new UserMessage('And in October?');
        $secondAnswer = new AssistantMessage('You paid 720.26 AED.');

        $this->assertSame([[$first, $call, $result, $answer], [$second, $secondAnswer]], Turns::of([$first, $call, $result, $answer, $second, $secondAnswer]));
    }

    #[Test]
    public function a_tool_result_and_a_summary_do_not_start_a_turn(): void
    {
        $this->assertFalse(Turns::starts(new ToolResultMessage(new Collection)));
        $this->assertFalse(Turns::starts(new SummaryMessage('<conversation_summary></conversation_summary>')));
        $this->assertFalse(Turns::starts(new AssistantMessage('An answer.')));
        $this->assertTrue(Turns::starts(new UserMessage('A question.')));
    }

    #[Test]
    public function a_message_before_the_first_message_of_the_user_goes_into_the_first_turn(): void
    {
        $summary = new SummaryMessage('<conversation_summary></conversation_summary>');
        $question = new UserMessage('A question.');

        $this->assertSame([[$summary, $question]], Turns::of([$summary, $question]));
        $this->assertSame([], Turns::of([]));
    }
}
