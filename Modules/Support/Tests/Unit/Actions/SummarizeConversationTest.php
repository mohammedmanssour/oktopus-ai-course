<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Actions\CheckConversationNotes;
use Modules\Support\Actions\SummarizeConversation;
use Modules\Support\Agents\ConversationSummaryAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Conversations\SummaryAttempt;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SummarizeConversationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'support.conversations.keep_turns' => 2,
            'support.conversations.summary_model' => 'claude-haiku-5-5',
        ]);
    }

    #[Test]
    public function the_turns_before_the_kept_turns_are_summarized_and_stored(): void
    {
        ConversationSummaryAgent::fake([$this->answer([$this->note(1, 'Trip 101 had a final fare of 10.00 AED.')])]);
        $conversation = $this->conversation(turns: 5);

        $attempt = SummarizeConversation::make()->handle($conversation);

        $this->assertInstanceOf(SummaryAttempt::class, $attempt);
        $this->assertNull($attempt->failure);
        $row = ConversationSummary::query()->sole();
        $this->assertTrue($row->is($attempt->summary));
        $this->assertSame($conversation->id, $row->conversation_id);
        $this->assertSame(3, $row->through_turn);
        $this->assertSame([['turn' => 1, 'source' => 'tool', 'text' => 'Trip 101 had a final fare of 10.00 AED.', 'tool' => 'LookupTrip', 'arguments' => ['trip_id' => 101]]], $row->summary['notes']);
        $this->assertSame([1, 0, 0], [$attempt->notes, $attempt->notesChanged, $attempt->notesDropped]);
        $this->assertSame('claude-haiku-5-5', $row->model);
        $this->assertSame((new ConversationSummaryAgent)->instructionsVersion(), $row->instructions_version);
        ConversationSummaryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5'
            && str_contains($prompt->prompt, 'turns 1 to 3')
            && str_contains($prompt->prompt, 'User: What was the fare of trip 103?')
            && ! str_contains($prompt->prompt, 'trip 104'));
    }

    #[Test]
    public function the_second_summary_starts_after_the_first_and_adds_its_notes_and_its_new_wishes_after_the_stored_ones(): void
    {
        ConversationSummaryAgent::fake([[...$this->answer([$this->note(4, 'Trip 104 had a final fare of 40.00 AED.')]), 'wishes' => ['Short answers.', 'Amounts without AED.', 'Amounts without AED.']]]);
        $conversation = $this->conversation(turns: 7);
        $first = ConversationSummary::factory()->create(['conversation_id' => $conversation->id, 'through_turn' => 3, 'summary' => [...ConversationSummary::factory()->raw()['summary'], 'wishes' => ['Short answers.']]]);

        $attempt = SummarizeConversation::make()->handle($conversation);

        $this->assertSame(5, $attempt?->summary?->through_turn);
        $this->assertSame([...$first->summary['notes'], ['turn' => 4, 'source' => 'tool', 'text' => 'Trip 104 had a final fare of 40.00 AED.', 'tool' => 'LookupTrip', 'arguments' => ['trip_id' => 104]]], $attempt->summary->summary['notes']);
        $this->assertSame(['Short answers.', 'Amounts without AED.'], $attempt->summary->summary['wishes']);
        ConversationSummaryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'turns 4 to 5')
            && str_contains($prompt->prompt, $first->block())
            && ! str_contains($prompt->prompt, 'trip 103?'));
    }

    #[Test]
    public function each_note_gets_the_source_that_its_turn_proves_and_the_log_has_the_counts_and_no_text(): void
    {
        $log = Log::spy();
        ConversationSummaryAgent::fake([$this->answer([
            $this->note(1, 'Trip 101 had a final fare of 10.00 AED.'),
            $this->note(2, 'Oktopus refunded 96.69 AED for trip 102.'),
            $this->note(2, 'Trip 102 had a final fare of 25.00 AED.'),
        ])]);

        $attempt = SummarizeConversation::make()->handle($this->conversation(turns: 5));

        $this->assertSame([2, 1, 1], [$attempt?->notes, $attempt->notesChanged, $attempt->notesDropped]);
        $this->assertSame(['tool', 'user'], array_column($attempt->summary->summary['notes'] ?? [], 'source'));
        $log->shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['notes'] === 2
            && $context['notes_changed'] === 1
            && $context['notes_dropped'] === [CheckConversationNotes::WrongTurn => 0, CheckConversationNotes::NoSource => 1]
            && ! str_contains((string) json_encode($context), '96.69'));
        $this->assertSame(['turn' => 2, 'source' => 'user', 'text' => 'Oktopus refunded 96.69 AED for trip 102.', 'tool' => null, 'arguments' => null], $attempt->summary->summary['notes'][1]);
    }

    #[Test]
    public function a_summary_with_an_invented_value_in_its_text_is_not_stored_and_the_log_has_no_text(): void
    {
        $log = Log::spy();
        ConversationSummaryAgent::fake([[...$this->answer([]), 'text' => 'The rider got a refund of 77.77 AED.']]);

        $attempt = SummarizeConversation::make()->handle($this->conversation(turns: 5));

        $this->assertSame(SummaryAttempt::InventedValues, $attempt?->failure);
        $this->assertNull($attempt->summary);
        $this->assertSame(0, ConversationSummary::query()->count());
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'values that are not in the conversation')
            && $context['invented_values'] === 1
            && ! str_contains((string) json_encode($context), '77.77'));
    }

    #[Test]
    public function a_summary_that_is_not_valid_is_not_stored(): void
    {
        ConversationSummaryAgent::fake([['notes' => [$this->note(1, 'Trip 101.')], 'text' => 'Fares.']]);

        $attempt = SummarizeConversation::make()->handle($this->conversation(turns: 5));

        $this->assertSame(SummaryAttempt::NotValid, $attempt?->failure);
        $this->assertSame(0, ConversationSummary::query()->count());
    }

    #[Test]
    public function an_error_of_the_ai_provider_becomes_an_exception_of_the_app_and_stores_nothing(): void
    {
        ConversationSummaryAgent::fake(fn () => throw ProviderOverloadedException::forProvider('anthropic'));

        try {
            SummarizeConversation::make()->handle($this->conversation(turns: 5));
            $this->fail('The action did not throw.');
        } catch (AiProviderUnavailableException) {
            $this->assertSame(0, ConversationSummary::query()->count());
        }
    }

    #[Test]
    public function no_request_when_each_turn_before_the_kept_turns_has_a_summary(): void
    {
        ConversationSummaryAgent::fake();
        $conversation = $this->conversation(turns: 5);
        ConversationSummary::factory()->create(['conversation_id' => $conversation->id, 'through_turn' => 3]);

        $this->assertNull(SummarizeConversation::make()->handle($conversation));
        $this->assertNull(SummarizeConversation::make()->handle($this->conversation(turns: 2)));
        ConversationSummaryAgent::assertNeverPrompted();
    }

    #[Test]
    public function a_history_that_starts_after_the_newest_summary_counts_its_turns_from_its_first_turn(): void
    {
        config(['support.conversations.keep_turns' => 3]);
        $conversation = $this->conversation(turns: 8, firstTurn: 4);
        ConversationSummary::factory()->create(['conversation_id' => $conversation->id, 'through_turn' => 3]);
        ConversationSummaryAgent::fake([$this->answer([$this->note(4, 'Trip 104 had a final fare of 40.00 AED.'), $this->note(5, 'Trip 105 had a final fare of 50.00 AED.')])]);

        $attempt = SummarizeConversation::make()->handle($conversation);

        $this->assertSame(5, $attempt?->summary?->through_turn);
        $this->assertSame([1, 2, 4, 5], array_column($attempt->summary->summary['notes'], 'turn'), 'The notes of the stored summary stay first.');
        $this->assertSame([0, 0], [$attempt->notesChanged, $attempt->notesDropped]);
        ConversationSummaryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'trip 104') && str_contains($prompt->prompt, 'trip 105') && ! str_contains($prompt->prompt, 'trip 106'));
    }

    #[Test]
    public function a_summary_is_due_above_the_threshold_and_only_for_turns_without_one(): void
    {
        $conversation = $this->conversation(turns: 5);
        config(['support.conversations.context_limit' => 100000, 'support.conversations.summarize_at' => 0.5]);

        $this->assertFalse(SummarizeConversation::isDue(null, Channel::UserApp, $conversation));

        config(['support.conversations.context_limit' => 1000]);

        $this->assertTrue(SummarizeConversation::isDue(null, Channel::UserApp, $conversation));

        ConversationSummary::factory()->create(['conversation_id' => $conversation->id, 'through_turn' => 3]);

        $this->assertFalse(SummarizeConversation::isDue(null, Channel::UserApp, $conversation));
    }

    #[Test]
    public function the_threshold_reserves_the_block_of_help_articles_of_the_next_question(): void
    {
        $conversation = $this->conversation(turns: 5);
        $estimate = ContextLimit::estimate(null, Channel::UserApp, '', $conversation);
        config(['support.conversations.context_limit' => $estimate * 2 + 1000, 'support.conversations.summarize_at' => 0.5]);

        $this->assertFalse(SummarizeConversation::isDue(null, Channel::UserApp, $conversation), 'The retrieval is off in a test: the estimate is below the threshold.');

        config(['support.articles.context.limit' => 3, 'support.articles.context.max_tokens' => 2500]);

        $this->assertTrue(SummarizeConversation::isDue(null, Channel::UserApp, $conversation), 'With the reserve of 2,500 tokens, the next turn starts above the threshold.');
    }

    /**
     * A stored conversation of turns about one trip each: turn n asks about trip 100 + n and states a refund, LookupTrip
     * reads it, and the assistant answers with its final fare. The history starts at the first turn.
     */
    private function conversation(int $turns, int $firstTurn = 1): Conversation
    {
        $history = [];

        for ($turn = $firstTurn; $turn <= $turns; $turn++) {
            $trip = 100 + $turn;
            $history[] = new UserMessage("What was the fare of trip {$trip}? I think Oktopus refunded 96.69 AED.");
            $history[] = new AssistantMessage('', new Collection([new ToolCall("call-{$turn}", 'LookupTrip', ['trip_id' => $trip])]));
            $history[] = new ToolResultMessage(new Collection([new ToolResult("call-{$turn}", 'LookupTrip', ['trip_id' => $trip], sprintf('Trip %d. Final fare: %d.00.', $trip, $turn * 10))]));
            $history[] = new AssistantMessage(sprintf('The final fare of trip %d was %d.00 AED.', $trip, $turn * 10));
        }

        return new Conversation(StoredConversation::factory()->create()->id, $history, $turns + 1, $firstTurn);
    }

    /**
     * A note that the model proposes with the source "tool" and the tool LookupTrip.
     *
     * @return array{turn: int, source: string, tool: ?string, text: string}
     */
    private function note(int $turn, string $text): array
    {
        return ['turn' => $turn, 'source' => 'tool', 'tool' => 'LookupTrip', 'text' => $text];
    }

    /**
     * @param  list<array{turn: int, source: string, tool: ?string, text: string}>  $notes
     * @return array{notes: list<array{turn: int, source: string, tool: ?string, text: string}>, wishes: list<string>, open_questions: list<string>, text: string}
     */
    private function answer(array $notes): array
    {
        return ['notes' => $notes, 'wishes' => [], 'open_questions' => [], 'text' => 'The rider asks about the fares of the trips.'];
    }
}
