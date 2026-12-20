<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Support\Actions\SummarizeConversation;
use Modules\Support\Agents\ConversationSummaryAgent;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Conversations\SummaryAttempt;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\ConversationSummary;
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
        ConversationSummaryAgent::fake([$this->answer(['Turn 1: trip 101 had a final fare of 10.00 AED.'])]);
        $conversation = $this->conversation(turns: 5);

        $attempt = SummarizeConversation::make()->handle($conversation);

        $this->assertInstanceOf(SummaryAttempt::class, $attempt);
        $this->assertNull($attempt->failure);
        $row = ConversationSummary::query()->sole();
        $this->assertTrue($row->is($attempt->summary));
        $this->assertSame($conversation->id, $row->conversation_id);
        $this->assertSame(3, $row->through_turn);
        $this->assertSame(['Turn 1: trip 101 had a final fare of 10.00 AED.'], $row->summary['facts']);
        $this->assertSame('claude-haiku-5-5', $row->model);
        $this->assertSame((new ConversationSummaryAgent)->instructionsVersion(), $row->instructions_version);
        ConversationSummaryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5'
            && str_contains($prompt->prompt, 'turns 1 to 3')
            && str_contains($prompt->prompt, 'User: What was the fare of trip 103?')
            && ! str_contains($prompt->prompt, 'trip 104'));
    }

    #[Test]
    public function the_second_summary_starts_after_the_first_and_adds_its_facts_after_the_stored_ones(): void
    {
        ConversationSummaryAgent::fake([$this->answer(['Turn 4: trip 104 had a final fare of 40.00 AED.'])]);
        $conversation = $this->conversation(turns: 7);
        $first = ConversationSummary::factory()->create(['conversation_id' => $conversation->id, 'through_turn' => 3]);

        $attempt = SummarizeConversation::make()->handle($conversation);

        $this->assertSame(5, $attempt?->summary?->through_turn);
        $this->assertSame([...$first->summary['facts'], 'Turn 4: trip 104 had a final fare of 40.00 AED.'], $attempt->summary->summary['facts']);
        ConversationSummaryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'turns 4 to 5')
            && str_contains($prompt->prompt, $first->block())
            && ! str_contains($prompt->prompt, 'trip 103?'));
    }

    #[Test]
    public function a_summary_with_an_invented_value_is_not_stored_and_the_log_has_no_text(): void
    {
        $log = Log::spy();
        ConversationSummaryAgent::fake([$this->answer(['Turn 1: trip 101 had a final fare of 96.69 AED.'])]);

        $attempt = SummarizeConversation::make()->handle($this->conversation(turns: 5));

        $this->assertSame(SummaryAttempt::InventedValues, $attempt?->failure);
        $this->assertNull($attempt->summary);
        $this->assertSame(0, ConversationSummary::query()->count());
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'values that are not in the conversation')
            && $context['invented_values'] === 1
            && ! str_contains((string) json_encode($context), '96.69'));
    }

    #[Test]
    public function a_summary_that_is_not_valid_is_not_stored(): void
    {
        ConversationSummaryAgent::fake([['facts' => ['Turn 1: trip 101.'], 'text' => 'Fares.']]);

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

    /**
     * A conversation of turns about one trip each: turn n asks about trip 100 + n.
     */
    private function conversation(int $turns): Conversation
    {
        $history = [];

        for ($turn = 1; $turn <= $turns; $turn++) {
            $trip = 100 + $turn;
            $history[] = new UserMessage("What was the fare of trip {$trip}?");
            $history[] = new AssistantMessage(sprintf('The final fare of trip %d was %d.00 AED.', $trip, $turn * 10));
        }

        return new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10', $history, $turns + 1);
    }

    /**
     * @param  list<string>  $facts
     * @return array{facts: list<string>, wishes: list<string>, open_questions: list<string>, text: string}
     */
    private function answer(array $facts): array
    {
        return ['facts' => $facts, 'wishes' => [], 'open_questions' => [], 'text' => 'The rider asks about the fares of the trips.'];
    }
}
