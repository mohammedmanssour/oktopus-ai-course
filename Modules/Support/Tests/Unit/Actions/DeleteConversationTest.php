<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Models\ConversationMessage;
use Modules\Ai\Models\ContextStep;
use Modules\Support\Actions\DeleteConversation;
use Modules\Support\Conversations\ConversationLock;
use Modules\Support\Exceptions\ConversationBusyException;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tests\Support\StoresTurns;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class DeleteConversationTest extends TestCase
{
    use RefreshDatabase,
        StoresTurns;

    private StoredConversation $stored;

    private StoredConversation $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stored = StoredConversation::factory()->create();
        $this->storeTurns($this->stored, 3);
        ConversationSummary::factory()->create(['conversation_id' => $this->stored->id, 'through_turn' => 2]);
        ContextStep::factory()->count(3)->create(['conversation_id' => $this->stored->id]);
        $this->other = StoredConversation::factory()->create();
        $this->storeTurns($this->other, 1);
    }

    #[Test]
    public function it_deletes_the_messages_the_summaries_with_their_notes_and_the_conversation_and_the_inspector_rows_stay(): void
    {
        DeleteConversation::make()->handle($this->stored);

        $this->assertNull(StoredConversation::query()->find($this->stored->id));
        $this->assertSame(0, ConversationMessage::query()->where('conversation_id', $this->stored->id)->count());
        $this->assertSame(0, ConversationSummary::query()->where('conversation_id', $this->stored->id)->count());
        $this->assertSame(3, ContextStep::query()->where('conversation_id', $this->stored->id)->count());
        $this->assertSame(2, $this->other->messages()->count());
    }

    #[Test]
    public function a_conversation_with_a_run_in_progress_is_refused_and_each_row_stays(): void
    {
        $run = ConversationLock::take($this->stored->id);

        try {
            DeleteConversation::make()->handle($this->stored);
            $this->fail('The delete did not wait for the run.');
        } catch (ConversationBusyException) {
            $this->assertSame(6, $this->stored->messages()->count());
            $this->assertSame(1, $this->stored->summaries()->count());
        } finally {
            $run->release();
        }
    }

    #[Test]
    public function a_failure_in_the_transaction_keeps_each_row_and_releases_the_lock(): void
    {
        StoredConversation::deleting(fn () => throw new RuntimeException('The database refused the delete.'));

        try {
            DeleteConversation::make()->handle($this->stored);
            $this->fail('The delete did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The database refused the delete.', $exception->getMessage());
        }

        $this->assertSame(6, $this->stored->messages()->count());
        $this->assertSame(1, $this->stored->summaries()->count());
        $this->assertNotNull(StoredConversation::query()->find($this->stored->id));
        ConversationLock::take($this->stored->id)->release();
    }
}
