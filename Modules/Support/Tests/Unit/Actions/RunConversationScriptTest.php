<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Ai\Models\ContextStep;
use Modules\Support\Actions\RunConversationScript;
use Modules\Support\Agents\ConversationSummaryAgent;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\ConversationScript;
use Modules\Support\Conversations\TurnResult;
use Modules\Support\Enums\ConversationStop;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Unit\Conversations\ConversationScriptTest;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RunConversationScriptTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    private User $omar;

    private Trip $trip;

    private ConversationScript $script;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inspector.enabled' => true]);
        $this->omar = User::factory()->create(['email' => 'omar@oktopus.test', 'timezone' => 'Asia/Dubai']);
        $this->trip = Trip::factory()->for($this->omar, 'rider')->paid()->create();
        $this->script = ConversationScript::fromFile(ConversationScriptTest::ThreeTurns);
    }

    #[Test]
    public function it_runs_each_turn_and_gives_the_answer_and_the_tokens_of_each(): void
    {
        $this->fakeThreeTurns();

        $run = RunConversationScript::make()->handle($this->script);

        $this->assertNull($run->stop);
        $this->assertSame([3, 3], [$run->lastTurn(), $run->scriptTurns]);
        $this->assertSame(4, $run->steps());
        $this->assertSame([5400 + 6100 + 6400, 180 + 60 + 20], [$run->inputTokens(), $run->outputTokens()]);
        $this->assertSame(6400, $run->largestStepInputTokens());
        $this->assertSame(['The final fare was 46.07 AED.', 'The estimate was 44.98 AED.', 'You are welcome.'], array_map(fn (TurnResult $turn): string => $turn->answer->text, $run->turns));
        $this->assertSame([['LookupTrip'], [], []], array_map(fn (TurnResult $turn): array => $turn->tools(), $run->turns));
        $this->assertSame([0, 6100, 6400], array_map(fn (TurnResult $turn): int => $turn->firstStepInputTokens, $run->turns));
        $this->assertSame(round((6400 + 20) / ContextLimit::tokens(), 2), $run->turns[2]->contextShare);
    }

    #[Test]
    public function each_turn_sends_a_longer_history_and_the_history_of_a_later_turn_has_the_tool_result_of_the_first(): void
    {
        $this->fakeThreeTurns();

        $run = RunConversationScript::make()->handle($this->script);

        $steps = ContextStep::query()->where('conversation_id', $run->conversationId)->orderBy('id')->get();
        $this->assertSame([1, 1, 2, 3], $steps->pluck('turn')->all());
        $this->assertSame([0, 0], [$steps[0]->sizes['history_messages'], $steps[1]->sizes['history_messages']]);
        $this->assertGreaterThan(0, $steps[2]->sizes['history_messages']);
        $this->assertGreaterThan($steps[2]->sizes['history_messages'], $steps[3]->sizes['history_messages']);
        $this->assertSame($steps[1]->sizes['tool_results']['LookupTrip'], $steps[2]->sizes['history_tool_results']);
        $this->assertSame($steps[2]->sizes['history_tool_results'], $steps[3]->sizes['history_tool_results']);
        $this->assertSame([], $steps[3]->sizes['tool_results']);
    }

    #[Test]
    public function each_turn_has_the_prompt_of_a_question_with_the_moment_of_the_script(): void
    {
        $this->fakeThreeTurns();

        RunConversationScript::make()->handle($this->script, turns: 2);

        SupportAgent::assertPrompted(QuestionPrompt::for('What was the final fare of my last trip?', $this->script->askedAt(1, $this->omar)));
        SupportAgent::assertPrompted(QuestionPrompt::for('And the estimate?', $this->script->askedAt(2, $this->omar)));
        SupportAgent::assertNotPrompted(QuestionPrompt::for('Thank you.', $this->script->askedAt(3, $this->omar)));
    }

    #[Test]
    public function each_turn_is_stored_in_one_conversation_and_the_run_deletes_it_with_its_messages_and_keeps_the_inspector_rows(): void
    {
        $this->fakeThreeTurns();

        $run = RunConversationScript::make()->handle($this->script);

        $this->assertSame([0, 0], [StoredConversation::query()->count(), ConversationMessage::query()->count()]);
        $this->assertSame(4, ContextStep::query()->where('conversation_id', $run->conversationId)->count());
    }

    #[Test]
    public function with_keep_the_conversation_stays_with_each_turn(): void
    {
        $this->fakeThreeTurns();

        $run = RunConversationScript::make()->handle($this->script, keep: true);

        $stored = StoredConversation::query()->findOrFail($run->conversationId);
        $this->assertSame([$this->omar->id, 'What was the final fare of my last trip?'], [$stored->participant_id, $stored->title]);
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user', 'assistant'], $stored->messages()->orderBy('id')->pluck('role')->all());
    }

    #[Test]
    public function without_the_budget_the_run_uses_no_daily_token_budget(): void
    {
        $this->fakeThreeTurns();

        RunConversationScript::make()->handle($this->script);

        $this->assertSame(0, QuestionTokenUsage::usedToday($this->omar));
    }

    #[Test]
    public function with_the_budget_each_step_counts_and_the_run_ends_at_the_turn_that_the_chat_route_refuses(): void
    {
        config(['support.questions.daily_token_budget' => 10000]);
        $this->fakeThreeTurns();

        $run = RunConversationScript::make()->handle($this->script, countBudget: true);

        $this->assertSame(ConversationStop::TokenBudget, $run->stop);
        $this->assertSame(2, $run->lastTurn());
        $this->assertStringStartsWith('You reached the limit of questions for today.', (string) $run->stopMessage);
        $this->assertSame(5400 + 180 + 6100 + 60, QuestionTokenUsage::usedToday($this->omar));
    }

    #[Test]
    public function a_turn_whose_context_is_above_the_limit_does_not_run_and_the_conversation_is_full(): void
    {
        $this->fakeThreeTurns();
        $firstTurn = ContextLimit::estimate($this->omar, $this->script->channel, QuestionPrompt::for($this->script->turns[0]->text, $this->script->askedAt(1, $this->omar)));
        config(['support.conversations.context_limit' => $firstTurn + 20]);

        $run = RunConversationScript::make()->handle($this->script);

        $this->assertSame(ConversationStop::Full, $run->stop);
        $this->assertSame(1, $run->lastTurn());
        $this->assertSame('This conversation is full. Start a new conversation to ask your next question.', $run->stopMessage);
        SupportAgent::assertNotPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'And the estimate?'));
    }

    #[Test]
    public function an_error_of_the_ai_provider_ends_the_run_with_the_turns_that_ran(): void
    {
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        $run = RunConversationScript::make()->handle($this->script);

        $this->assertSame(ConversationStop::ProviderError, $run->stop);
        $this->assertSame(0, $run->lastTurn());
        $this->assertNotNull($run->stopMessage);
    }

    #[Test]
    public function the_caller_can_stop_the_run_after_a_turn_and_limit_the_turns(): void
    {
        $this->fakeThreeTurns();
        $seen = [];

        $run = RunConversationScript::make()->handle($this->script, afterTurn: function (TurnResult $turn) use (&$seen): bool {
            $seen[] = $turn->turn;

            return false;
        });

        $this->assertSame(ConversationStop::Caller, $run->stop);
        $this->assertSame([1], $seen);

        $this->fakeThreeTurns();
        $limited = RunConversationScript::make()->handle($this->script, turns: 1, afterTurn: fn (): bool => false);

        $this->assertNull($limited->stop, 'A run that reached its last turn did not stop early.');
        $this->assertSame([1, 1], [$limited->lastTurn(), $limited->scriptTurns]);
    }

    /**
     * Turn 1 reads the trip and answers. Turns 2 and 3 answer from the history.
     */
    #[Test]
    public function a_conversation_summary_is_made_between_two_turns_and_the_next_turn_reads_it(): void
    {
        config(['support.conversations.keep_turns' => 1, 'support.conversations.summarize_at' => 0.0]);
        $this->fakeThreeTurns();
        ConversationSummaryAgent::fake(fn (): array => ['notes' => [['turn' => 1, 'source' => 'tool', 'tool' => 'LookupTrip', 'text' => 'The final fare was 46.07 AED.']], 'wishes' => [], 'open_questions' => [], 'text' => 'The rider asks about a trip.']);

        $run = RunConversationScript::make()->handle($this->script);

        $this->assertSame([null, 1, 2], array_map(fn (TurnResult $turn): ?int => $turn->summary?->summary?->through_turn, $run->turns));
        $this->assertCount(2, $run->summaries());
        $this->assertSame([0, 0], [$run->turns[1]->removedCharacters, $run->turns[2]->removedCharacters], 'Turn 3 reads the history from turn 2: turn 1 is not read.');
        $step = ContextStep::query()->where('turn', 3)->firstOrFail();
        $this->assertSame(1, $step->summary_through_turn);
        $this->assertGreaterThan(0, $step->sizes['conversation_summary']);
    }

    #[Test]
    public function a_summary_that_fails_at_the_ai_provider_does_not_stop_the_conversation(): void
    {
        config(['support.conversations.keep_turns' => 1, 'support.conversations.summarize_at' => 0.0]);
        $this->fakeThreeTurns();
        ConversationSummaryAgent::fake(fn () => throw ProviderOverloadedException::forProvider('anthropic'));
        $log = Log::spy();

        $run = RunConversationScript::make()->handle($this->script);

        $this->assertNull($run->stop);
        $this->assertSame(3, $run->lastTurn());
        $this->assertSame([], $run->summaries());
        $log->shouldHaveReceived('warning')->twice()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'The conversation summary failed') && $context['exception'] === AiProviderUnavailableException::class);
    }

    private function fakeThreeTurns(): void
    {
        SupportAgent::fake([
            new ToolCall('call-1', 'LookupTrip', ['trip_id' => $this->trip->id]),
            $this->textResponse('The final fare was 46.07 AED.', 5400, 180),
            $this->textResponse('The estimate was 44.98 AED.', 6100, 60),
            $this->textResponse('You are welcome.', 6400, 20),
        ]);
    }
}
