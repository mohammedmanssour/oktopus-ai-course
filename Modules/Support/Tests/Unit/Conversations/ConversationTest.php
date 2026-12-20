<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Illuminate\Support\Str;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Tests\Support\MakesAnswers;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConversationTest extends TestCase
{
    use MakesAnswers;

    #[Test]
    public function a_new_conversation_has_an_id_no_history_and_the_first_turn_next(): void
    {
        $conversation = Conversation::start();

        $this->assertTrue(Str::isUuid($conversation->id));
        $this->assertSame([], $conversation->history);
        $this->assertSame(1, $conversation->turn);
    }

    #[Test]
    public function after_a_turn_the_history_has_the_prompt_each_assistant_message_and_each_tool_result(): void
    {
        $conversation = Conversation::start();

        $next = $conversation->after('What was the final fare?', $this->agentResponseWithToolCall('LookupTrip', ['trip_id' => 285], 'Final fare: 46.07, fully paid.'));

        $this->assertSame($conversation->id, $next->id);
        $this->assertSame(2, $next->turn);
        $this->assertSame([], $conversation->history, 'The object does not change.');
        $this->assertCount(4, $next->history);
        [$prompt, $call, $result, $answer] = $next->history;
        $this->assertInstanceOf(UserMessage::class, $prompt);
        $this->assertSame('What was the final fare?', $prompt->content);
        $this->assertInstanceOf(AssistantMessage::class, $call);
        $this->assertInstanceOf(ToolResultMessage::class, $result);
        $toolCall = $call->toolCalls->sole();
        $toolResult = $result->toolResults->sole();
        $this->assertSame(['LookupTrip', ['trip_id' => 285]], [$toolCall->name, $toolCall->arguments]);
        $this->assertSame('Final fare: 46.07, fully paid.', $toolResult->text());
        $this->assertSame($toolCall->id, $toolResult->id);
        $this->assertInstanceOf(AssistantMessage::class, $answer);
        $this->assertSame(self::AnswerText, $answer->content);
        $this->assertTrue($answer->toolCalls->isEmpty());
    }

    #[Test]
    public function each_turn_adds_its_messages_after_the_messages_of_the_turns_before_it(): void
    {
        $conversation = Conversation::start()
            ->after('What was the final fare?', $this->agentResponse('46.07 AED.'))
            ->after('And the estimate?', $this->agentResponse('44.98 AED.'));

        $this->assertSame(3, $conversation->turn);
        $this->assertSame(['What was the final fare?', '46.07 AED.', 'And the estimate?', '44.98 AED.'], array_map(fn ($message): ?string => $message->content, $conversation->history));
    }
}
