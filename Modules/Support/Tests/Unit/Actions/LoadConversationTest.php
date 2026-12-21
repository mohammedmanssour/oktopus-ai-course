<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Modules\Support\Actions\LoadConversation;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tests\Support\StoresTurns;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LoadConversationTest extends TestCase
{
    use RefreshDatabase,
        StoresTurns;

    #[Test]
    public function the_history_has_each_prompt_each_assistant_message_with_its_tool_calls_and_each_tool_result_in_sequence(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $stored = StoredConversation::factory()->ownedBy($user)->create();
        $this->storeTurns($stored, 2, $trip);

        $conversation = LoadConversation::make()->handle($stored);

        $this->assertSame([$stored->id, 3, 1], [$conversation->id, $conversation->turn, $conversation->firstTurn]);
        $this->assertSame(
            ['user', 'assistant', 'tool_result', 'assistant', 'user', 'assistant', 'tool_result', 'assistant'],
            array_map(fn (Message $message): string => $message instanceof ToolResultMessage ? 'tool_result' : $message->role->value, $conversation->history),
        );
        [$prompt, $call, $result, $answer] = $conversation->history;
        $this->assertSame('Question 1?', $prompt->content);
        $this->assertInstanceOf(AssistantMessage::class, $call);
        $this->assertSame(['call-1', 'LookupTrip', ['trip_id' => $trip->id]], [$call->toolCalls->sole()->id, $call->toolCalls->sole()->name, $call->toolCalls->sole()->arguments]);
        $this->assertInstanceOf(ToolResultMessage::class, $result);
        $this->assertSame('call-1', $result->toolResults->sole()->id);
        $this->assertStringStartsWith("Trip {$trip->id}. Status: completed.", $result->toolResults->sole()->text());
        $this->assertSame('Answer 1.', $answer->content);
    }

    #[Test]
    public function the_history_starts_at_the_first_turn_that_the_newest_summary_does_not_cover(): void
    {
        $stored = StoredConversation::factory()->create();
        $this->storeTurns($stored, 6);
        ConversationSummary::factory()->create(['conversation_id' => $stored->id, 'through_turn' => 2]);
        ConversationSummary::factory()->create(['conversation_id' => $stored->id, 'through_turn' => 4]);

        $conversation = LoadConversation::make()->handle($stored);

        $this->assertSame([7, 5], [$conversation->turn, $conversation->firstTurn]);
        $this->assertSame(['Question 5?', 'Answer 5.', 'Question 6?', 'Answer 6.'], array_map(fn (Message $message): string => (string) $message->content, $conversation->history));
    }

    #[Test]
    public function a_conversation_with_no_turn_has_no_history_and_the_first_turn_runs_next(): void
    {
        $conversation = LoadConversation::make()->handle(StoredConversation::factory()->create());

        $this->assertSame([[], 1, 1], [$conversation->history, $conversation->turn, $conversation->firstTurn]);
    }
}
