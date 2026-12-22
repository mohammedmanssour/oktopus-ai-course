<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Modules\Support\Actions\LoadConversation;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tests\Support\StoresTurns;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LoadConversationTest extends TestCase
{
    use RefreshDatabase,
        StoresTurns;

    #[Test]
    public function find_gives_the_conversation_of_the_user_in_the_app(): void
    {
        $user = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($user)->create();

        $this->assertTrue(LoadConversation::make()->find($user, Channel::UserApp, $stored->id)->is($stored));
    }

    #[Test]
    #[TestWith(['a different user'])]
    #[TestWith(['the other app'])]
    #[TestWith(['a deleted conversation'])]
    #[TestWith(['an unknown id'])]
    public function find_gives_the_same_not_found_for_each_conversation_that_is_not_a_conversation_of_the_user_in_the_app(string $case): void
    {
        $omar = User::factory()->create();
        $yusuf = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($omar)->create();

        [$user, $channel, $id] = match ($case) {
            'a different user' => [$yusuf, Channel::UserApp, $stored->id],
            'the other app' => [$omar, Channel::DriverApp, $stored->id],
            'a deleted conversation' => [$omar, Channel::UserApp, tap($stored->id, fn () => $stored->delete())],
            'an unknown id' => [$omar, Channel::UserApp, '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77'],
            default => $this->fail("No case {$case}."),
        };

        $this->expectException(ModelNotFoundException::class);

        LoadConversation::make()->find($user, $channel, $id);
    }

    #[Test]
    public function the_background_entry_reads_a_conversation_by_its_id_and_gives_null_for_a_deleted_one(): void
    {
        $stored = StoredConversation::factory()->create();

        $this->assertTrue(LoadConversation::make()->findForBackground($stored->id)?->is($stored));

        $stored->delete();

        $this->assertNull(LoadConversation::make()->findForBackground($stored->id));
    }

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
    public function in_the_history_a_tool_call_of_a_failed_turn_without_a_result_gets_the_result_of_the_sdk(): void
    {
        $stored = StoredConversation::factory()->create();
        $this->storeTurns($stored, 1);
        // A failed turn as the SDK stores it: the run stopped in a tool call, before the result.
        foreach ([['user', 'Question 2?', '[]', 'completed'], ['assistant', '', json_encode([['content' => '', 'tool_calls' => [['id' => 'call-2', 'name' => 'LookupTrip', 'arguments' => ['trip_id' => 285]]], 'reasoning' => '', 'replay_blocks' => [], 'provider_tool_calls' => []]]), 'failed']] as [$role, $content, $steps, $status]) {
            DB::table('agent_conversation_messages')->insert([
                'id' => (string) Str::uuid7(), 'conversation_id' => $stored->id, 'participant_type' => $stored->participant_type, 'participant_id' => $stored->participant_id,
                'agent' => SupportAgent::class, 'role' => $role, 'content' => $content, 'attachments' => '[]', 'steps' => $steps, 'usage' => '[]', 'meta' => '[]', 'status' => $status,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $history = LoadConversation::make()->handle($stored)->history;

        [$question, $call, $result] = array_slice($history, -3);
        $this->assertSame('Question 2?', $question->content);
        $this->assertInstanceOf(AssistantMessage::class, $call);
        $this->assertSame('call-2', $call->toolCalls->sole()->id);
        $this->assertInstanceOf(ToolResultMessage::class, $result);
        $this->assertSame(['call-2', 'This tool call was interrupted before a result was recorded, so it may or may not have run.'], [$result->toolResults->sole()->id, $result->toolResults->sole()->text()]);
    }

    #[Test]
    public function a_conversation_with_no_turn_has_no_history_and_the_first_turn_runs_next(): void
    {
        $conversation = LoadConversation::make()->handle(StoredConversation::factory()->create());

        $this->assertSame([[], 1, 1], [$conversation->history, $conversation->turn, $conversation->firstTurn]);
    }
}
