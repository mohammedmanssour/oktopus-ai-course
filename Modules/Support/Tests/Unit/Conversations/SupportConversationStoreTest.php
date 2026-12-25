<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Modules\Ai\Context\SummaryMessage;
use Modules\Ai\Middleware\CompactConversation;
use Modules\Support\Conversations\SupportConversationStore;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tests\Support\StoresTurns;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportConversationStoreTest extends TestCase
{
    use RefreshDatabase,
        StoresTurns;

    private const string Summary = "<conversation_summary>\nThis record covers the turns 1 to 40.\n</conversation_summary>";

    #[Test]
    public function the_store_of_the_sdk_is_the_store_of_oktopus(): void
    {
        $this->assertInstanceOf(SupportConversationStore::class, app(ConversationStore::class));
        $this->assertSame(app(ConversationStore::class), app(SupportConversationStore::class));
    }

    #[Test]
    public function the_history_from_a_turn_starts_at_the_user_row_of_that_turn_in_one_query(): void
    {
        $stored = StoredConversation::factory()->create();
        $this->storeTurns($stored, 60);

        DB::enableQueryLog();
        $history = app(SupportConversationStore::class)->historyFrom($stored->id, 41);

        $this->assertCount(1, DB::getQueryLog());
        $this->assertCount(40, $history);
        $this->assertSame(['Question 41?', 'Answer 41.'], [$history[0]->content, $history[1]->content]);
        $this->assertSame('Answer 60.', $history[39]->content);
    }

    #[Test]
    public function the_default_of_the_trait_starts_at_turn_11_and_compaction_then_removes_turns_that_the_summary_does_not_cover(): void
    {
        $stored = StoredConversation::factory()->create();
        $this->storeTurns($stored, 60);

        // RemembersConversations::messages(): the last 100 rows. 60 turns are 120 rows, so the history starts at turn 11.
        $sdk = app(ConversationStore::class)->getLatestConversationMessages($stored->id, 100)->all();
        $oktopus = app(SupportConversationStore::class)->historyFrom($stored->id, 41);

        $this->assertSame('Question 11?', $sdk[0]->content);

        // The summary covers the turns 1 to 40. Counted from 1, the history of the trait loses the turns 41 to 50.
        $fromTheTrait = (new CompactConversation(3, self::Summary, 40))->compact([...$sdk, new UserMessage('Question 61?')]);
        $fromTheStore = (new CompactConversation(3, self::Summary, 40, firstTurn: 41))->compact([...$oktopus, new UserMessage('Question 61?')]);

        $this->assertSame(['Question 51?', 'Question 61?'], [$this->firstQuestion($fromTheTrait), $this->lastQuestion($fromTheTrait)]);
        $this->assertSame(['Question 41?', 'Question 61?'], [$this->firstQuestion($fromTheStore), $this->lastQuestion($fromTheStore)]);
    }

    #[Test]
    public function a_turn_after_the_newest_turn_gives_no_history(): void
    {
        $stored = StoredConversation::factory()->create();
        $this->storeTurns($stored, 2);

        $this->assertSame([], app(SupportConversationStore::class)->historyFrom($stored->id, 3));
    }

    #[Test]
    public function the_prompt_of_a_question_is_read_by_the_id_of_its_row_and_an_answer_row_has_none(): void
    {
        $stored = StoredConversation::factory()->create();
        $this->storeTurns($stored, 2);
        $rows = DB::table('agent_conversation_messages')->where('conversation_id', $stored->id)->orderBy('id')->get();

        $this->assertSame('Question 2?', app(SupportConversationStore::class)->promptOf($rows[2]->id));
        $this->assertNull(app(SupportConversationStore::class)->promptOf($rows[3]->id));
        $this->assertNull(app(SupportConversationStore::class)->promptOf('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10'));
    }

    /**
     * @param  list<Message>  $messages
     */
    private function firstQuestion(array $messages): string
    {
        $this->assertInstanceOf(SummaryMessage::class, $messages[0]);

        return (string) $messages[1]->content;
    }

    /**
     * @param  list<Message>  $messages
     */
    private function lastQuestion(array $messages): string
    {
        return (string) $messages[count($messages) - 1]->content;
    }
}
