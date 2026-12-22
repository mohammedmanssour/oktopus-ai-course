<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Laravel\Ai\Models\ConversationMessage;
use Modules\Support\Conversations\ConversationLock;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tests\Support\StoresTurns;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PruneConversationsCommandTest extends TestCase
{
    use RefreshDatabase,
        StoresTurns;

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.conversations.retention_days' => 90]);
    }

    #[Test]
    public function it_deletes_each_conversation_whose_last_turn_is_older_than_the_retention_period(): void
    {
        $old = $this->conversationWithTurns(lastTurnDaysAgo: 91);
        $recent = $this->conversationWithTurns(lastTurnDaysAgo: 89);

        $this->prune()
            ->expectsOutputToContain('Retention period: 90 days after the last turn.')
            ->expectsOutputToContain('Deleted conversations: 1. After the retention period: 1. With no message: 0.')
            ->assertSuccessful();

        $this->assertNull(StoredConversation::query()->find($old->id));
        $this->assertSame(0, ConversationMessage::query()->where('conversation_id', $old->id)->count());
        $this->assertSame(4, $recent->messages()->count());
    }

    #[Test]
    public function it_deletes_a_conversation_with_no_message_after_one_day(): void
    {
        $this->travel(-25)->hours();
        $empty = StoredConversation::factory()->create();
        $this->travelBack();
        $new = StoredConversation::factory()->create();

        $this->prune()
            ->expectsOutputToContain('Deleted conversations: 1. After the retention period: 0. With no message: 1.')
            ->assertSuccessful();

        $this->assertSame([$new->id], StoredConversation::query()->pluck('id')->all());
        $this->assertNull(StoredConversation::query()->find($empty->id));
    }

    #[Test]
    public function a_conversation_with_a_run_in_progress_is_skipped_and_the_next_run_deletes_it(): void
    {
        $old = $this->conversationWithTurns(lastTurnDaysAgo: 120);
        $run = ConversationLock::take($old->id);

        $this->prune()
            ->expectsOutputToContain('Deleted conversations: 0. After the retention period: 0. With no message: 0.')
            ->expectsOutputToContain('Conversations with a run in progress: 1. The next run deletes them.')
            ->assertSuccessful();

        $run->release();
        $this->prune()->assertSuccessful();

        $this->assertSame(0, StoredConversation::query()->count());
    }

    #[Test]
    public function a_retention_period_below_one_day_is_refused_and_nothing_is_deleted(): void
    {
        config(['support.conversations.retention_days' => 0]);
        $this->conversationWithTurns(lastTurnDaysAgo: 120);

        $this->prune()
            ->expectsOutputToContain('support.conversations.retention_days must be a number of days above zero.')
            ->assertFailed();

        $this->assertSame(1, StoredConversation::query()->count());
    }

    #[Test]
    public function the_scheduler_runs_it_each_day(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'support:conversations:prune'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->sole()->expression);
    }

    private function prune(): PendingCommand
    {
        $command = $this->artisan('support:conversations:prune');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function conversationWithTurns(int $lastTurnDaysAgo): StoredConversation
    {
        $this->travel(-$lastTurnDaysAgo)->days();
        $stored = StoredConversation::factory()->create();
        $this->storeTurns($stored, 2);
        $this->travelBack();

        return $stored;
    }
}
