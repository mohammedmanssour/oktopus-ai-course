<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Enums\MessageStatus;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tests\Support\StoresTurns;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SupportConversationStore reads the rows that the SDK writes (ADR 0026). This test holds the form of those rows: run
 * it after each upgrade of the SDK. A change of the form fails here, before a conversation loses its history.
 */
class StoredRowFormTest extends TestCase
{
    use RefreshDatabase,
        StoresTurns;

    #[Test]
    public function a_turn_is_one_user_row_and_one_assistant_row_with_the_columns_and_the_step_keys_that_the_store_reads(): void
    {
        $user = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($user)->create();
        $this->storeTurns($stored, 1, Trip::factory()->for($user, 'rider')->paid()->create());

        $rows = DB::table('agent_conversation_messages')->where('conversation_id', $stored->id)->orderBy('id')->get();

        $this->assertSame(['user', 'assistant'], $rows->pluck('role')->all());
        $this->assertLessThan($rows[1]->id, $rows[0]->id, 'The sequence of the ids is the sequence of the rows.');

        foreach (['id', 'conversation_id', 'participant_id', 'role', 'content', 'attachments', 'steps', 'meta', 'status'] as $column) {
            $this->assertObjectHasProperty($column, $rows[0]);
        }

        $this->assertSame(['Question 1?', '[]'], [$rows[0]->content, $rows[0]->attachments]);
        $this->assertSame(MessageStatus::Completed->value, $rows[1]->status);
        $steps = json_decode($rows[1]->steps, true);
        $this->assertCount(2, $steps);
        $this->assertSame(['content', 'tool_calls', 'reasoning', 'replay_blocks', 'provider_tool_calls'], array_keys($steps[0]));
        $this->assertSame(['id', 'name', 'arguments', 'result'], array_values(array_intersect(['id', 'name', 'arguments', 'result'], array_keys($steps[0]['tool_calls'][0]))));
    }
}
