<?php

namespace Modules\Support\Tests\Unit\Actions;

use Generator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolResult;
use Laravel\Ai\Streaming\Protocols\StreamProtocol;
use Mockery;
use Modules\Ai\Models\ContextStep;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Actions\LoadConversation;
use Modules\Support\Actions\LogAnswer;
use Modules\Support\Actions\PrepareQuestion;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Actions\StreamQuestion;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ConversationLock;
use Modules\Support\Data\QuestionData;
use Modules\Support\Exceptions\ConversationBusyException;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Jobs\SummarizeConversationJob;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Streaming\SupportChatProtocol;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Support\Tests\Support\StoresTurns;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StreamQuestionTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase,
        StoresTurns;

    private const string QUESTION = 'Why is my final fare higher than the estimate?';

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.questions.daily_token_budget' => 10000]);
    }

    #[Test]
    public function the_stream_has_the_events_of_each_step_and_a_whole_stream_counts_each_step_one_time(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), $this->textResponse(self::AnswerText, 5400, 180)]);
        $recorder = RecordTokenUsage::spy();

        $events = iterator_to_array(StreamQuestion::make()->handle($user, $this->question($trip->id)), false);

        $this->assertCount(2, array_filter($events, fn (object $event): bool => $event instanceof StreamStart));
        $this->assertCount(1, array_filter($events, fn (object $event): bool => $event instanceof ToolResult));
        $this->assertSame(self::AnswerText, TextDelta::combine($events));
        $recorder->shouldHaveReceived('handle')->twice();
        $recorder->shouldHaveReceived('handle')->with(Mockery::on(fn (User $asker): bool => $asker->is($user)), 0, 0)->once();
        $recorder->shouldHaveReceived('handle')->with(Mockery::on(fn (User $asker): bool => $asker->is($user)), 5400, 180)->once();
    }

    #[Test]
    public function a_stream_that_the_reader_stops_after_the_first_step_keeps_the_usage_and_the_inspector_row_of_that_step_and_writes_no_log_line(): void
    {
        config(['inspector.enabled' => true]);
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), $this->textResponse(self::AnswerText, 5400, 180)]);
        $recorder = RecordTokenUsage::spy();
        LogAnswer::mock()->shouldNotReceive('handle');

        StreamQuestion::make()->handle($user, $this->question($trip->id))
            ->each(fn (object $event): bool => ! $event instanceof ToolResult);

        $recorder->shouldHaveReceived('handle')->once();
        $recorder->shouldHaveReceived('handle')->with(Mockery::on(fn (User $asker): bool => $asker->is($user)), 0, 0)->once();
        $this->assertSame([1], ContextStep::query()->pluck('step')->all());
    }

    #[Test]
    public function after_the_last_event_it_logs_the_steps_and_each_tool_call(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), $this->textResponse(self::AnswerText, 5400, 180)]);
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(
            fn (array $context): bool => $context['user_id'] === $user->id && $context['steps'] === 2 && $context['tool_calls'] === 1 && $context['input_tokens'] === 5400,
        ));
        Log::shouldReceive('info')->once()->with('The model called a tool.', ['user_id' => $user->id, 'name' => 'LookupTrip', 'arguments' => ['trip_id' => $trip->id]]);

        iterator_to_array(StreamQuestion::make()->handle($user, $this->question($trip->id)), false);
    }

    #[Test]
    public function the_model_gets_the_help_articles_of_the_question_the_sdk_stores_them_and_the_log_names_them(): void
    {
        $user = User::factory()->create();
        $this->withRetrievalFor(self::QUESTION);
        SupportAgent::fake([$this->textResponse(self::AnswerText, 5400, 180)]);
        Log::shouldReceive('info')->once()->with('An embedding request ended.', Mockery::type('array'));
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(
            fn (array $context): bool => $context['help_articles'] === ['pay-an-unpaid-trip'] && $context['help_articles_first_similarity'] === 0.981 && $context['help_articles_retrieval'] === 'completed',
        ));

        iterator_to_array(StreamQuestion::make()->handle($user, $this->question()), false);

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<help_article slug=\"pay-an-unpaid-trip\" title=\"Settle an unpaid trip\">\nOpen the trip in the app, and tap Pay.\n</help_article>"));
        $this->assertStringContainsString('<help_article slug="pay-an-unpaid-trip"', (string) StoredConversation::query()->sole()->messages()->where('role', 'user')->sole()->content);
    }

    #[Test]
    public function the_next_turn_sends_the_help_articles_of_the_earlier_turn_as_one_line_and_its_own_articles_whole(): void
    {
        $user = User::factory()->create();
        $this->withRetrievalFor(self::QUESTION);
        SupportAgent::fake([$this->textResponse(self::AnswerText, 5400, 180), $this->textResponse(self::AnswerText, 5600, 180)]);
        iterator_to_array(StreamQuestion::make()->handle($user, $this->question()), false);
        $agent = (new SupportAgent($user))->continues(LoadConversation::make()->handle(StoredConversation::query()->sole()));

        $sent = $agent->compaction()->compact([...$agent->messages(), new UserMessage(PrepareQuestion::make()->handle($user, $this->question())->prompt)]);

        $this->assertStringContainsString('Help articles of that turn: pay-an-unpaid-trip.', (string) $sent[0]->content);
        $this->assertStringNotContainsString('tap Pay', (string) $sent[0]->content);
        $this->assertStringContainsString('Open the trip in the app, and tap Pay.', (string) $sent[2]->content);
    }

    #[Test]
    public function the_run_starts_when_the_stream_is_read_and_not_before(): void
    {
        $requests = collect();
        SupportAgent::fake(function (string $prompt) use ($requests): string {
            $requests->push($prompt);

            return self::AnswerText;
        });

        $stream = StreamQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertCount(0, $requests);

        iterator_to_array($stream, false);

        $this->assertCount(1, $requests);
    }

    #[Test]
    public function a_trip_of_another_user_is_not_found_before_the_stream_and_the_agent_gets_no_prompt(): void
    {
        SupportAgent::fake([self::AnswerText]);
        $trip = Trip::factory()->paid()->create();

        try {
            StreamQuestion::make()->handle(User::factory()->create(), $this->question($trip->id));
            $this->fail('The action did not throw.');
        } catch (ModelNotFoundException) {
            SupportAgent::assertNeverPrompted();
        }
    }

    #[Test]
    public function above_the_context_limit_it_throws_before_the_stream_and_the_agent_gets_no_prompt(): void
    {
        config(['support.conversations.context_limit' => 100]);
        SupportAgent::fake([self::AnswerText]);

        try {
            StreamQuestion::make()->handle(User::factory()->create(), $this->question());
            $this->fail('The action did not throw.');
        } catch (ConversationFullException) {
            SupportAgent::assertNeverPrompted();
        }
    }

    #[Test]
    public function at_the_budget_it_throws_before_the_stream_and_the_agent_gets_no_prompt(): void
    {
        SupportAgent::fake([self::AnswerText]);
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 9000, 1000);

        try {
            StreamQuestion::make()->handle($user, $this->question());
            $this->fail('The action did not throw.');
        } catch (TokenBudgetExceededException) {
            SupportAgent::assertNeverPrompted();
        }
    }

    #[Test]
    public function an_error_of_the_ai_provider_on_the_first_step_is_a_warning_and_records_no_usage(): void
    {
        $user = User::factory()->create();
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));
        Log::shouldReceive('warning')->once()->with('A streamed answer failed after the stream started.', [
            'user_id' => $user->id,
            'exception' => ProviderConnectionException::class,
        ]);

        try {
            iterator_to_array(StreamQuestion::make()->handle($user, $this->question()), false);
            $this->fail('The stream did not throw.');
        } catch (ProviderConnectionException) {
            $this->assertSame(0, QuestionTokenUsage::usedToday($user));
        }
    }

    #[Test]
    public function a_question_without_a_conversation_starts_one_and_the_sdk_stores_the_turn_in_it(): void
    {
        $user = User::factory()->create();
        SupportAgent::fake([self::AnswerText]);

        $stream = StreamQuestion::make()->handle($user, $this->question(), Channel::DriverApp);
        iterator_to_array($stream, false);

        $stored = StoredConversation::query()->sole();
        $this->assertSame([$user->id, Channel::DriverApp, self::QUESTION], [$stored->participant_id, $stored->channel, $stored->title]);
        $this->assertSame(['user', 'assistant'], $stored->messages()->orderBy('id')->pluck('role')->all());
        $this->assertSame($stored->id, $stream->conversationId);
        ConversationTitleAgent::assertNeverPrompted();
    }

    #[Test]
    public function a_question_with_a_conversation_id_sends_the_stored_history_before_the_prompt(): void
    {
        $user = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($user)->create();
        $this->storeTurns($stored, 2);
        SupportAgent::fake([self::AnswerText]);

        iterator_to_array(StreamQuestion::make()->handle($user, $this->question(conversationId: $stored->id)), false);

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $this->historyOf($prompt) === ['Question 1?', 'Answer 1.', 'Question 2?', 'Answer 2.']);
        $this->assertSame(6, $stored->messages()->count());
        $this->assertSame(1, StoredConversation::query()->count());
    }

    #[Test]
    public function an_unknown_conversation_is_not_found_and_the_agent_gets_no_prompt(): void
    {
        SupportAgent::fake([self::AnswerText]);

        try {
            StreamQuestion::make()->handle(User::factory()->create(), $this->question(conversationId: '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77'));
            $this->fail('The action did not throw.');
        } catch (ModelNotFoundException) {
            SupportAgent::assertNeverPrompted();
            $this->assertSame(0, StoredConversation::query()->count());
        }
    }

    #[Test]
    public function a_refused_question_writes_no_conversation_row(): void
    {
        config(['support.conversations.context_limit' => 100]);
        SupportAgent::fake([self::AnswerText]);

        try {
            StreamQuestion::make()->handle(User::factory()->create(), $this->question());
            $this->fail('The action did not throw.');
        } catch (ConversationFullException) {
            $this->assertSame(0, StoredConversation::query()->count());
        }
    }

    #[Test]
    public function a_second_question_during_a_run_is_busy_and_the_agent_gets_no_prompt(): void
    {
        $user = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($user)->create();
        $requests = collect();
        SupportAgent::fake(function (string $prompt) use ($requests): string {
            $requests->push($prompt);

            return self::AnswerText;
        });

        $first = StreamQuestion::make()->handle($user, $this->question(conversationId: $stored->id));

        try {
            StreamQuestion::make()->handle($user, $this->question(conversationId: $stored->id));
            $this->fail('The action did not throw.');
        } catch (ConversationBusyException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertSame(['message' => 'An answer in this conversation is not complete yet. Wait for it, then send your question again.', 'code' => 'conversation_busy'], $exception->render()->getData(true));
        }

        iterator_to_array($first, false);
        $this->assertCount(1, $requests, 'Only the first question reached the model.');
        $this->assertLockIsFree($stored->id);
    }

    #[Test]
    public function the_lock_is_free_after_a_refused_question_and_after_an_error_of_the_ai_provider(): void
    {
        $user = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($user)->create();
        RecordTokenUsage::make()->handle($user, 9000, 1000);

        try {
            StreamQuestion::make()->handle($user, $this->question(conversationId: $stored->id));
            $this->fail('The action did not throw.');
        } catch (TokenBudgetExceededException) {
            $this->assertLockIsFree($stored->id);
        }

        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        try {
            iterator_to_array(StreamQuestion::make()->handle($user, $this->question(conversationId: $stored->id), countBudget: false), false);
            $this->fail('The stream did not throw.');
        } catch (ProviderConnectionException) {
            $this->assertLockIsFree($stored->id);
        }
    }

    #[Test]
    public function the_lock_is_free_when_the_parts_stop_before_the_last_event_and_no_turn_is_stored(): void
    {
        $user = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($user)->create();
        SupportAgent::fake([self::AnswerText]);
        $stream = StreamQuestion::make()->handle($user, $this->question(conversationId: $stored->id));
        $protocol = (fn (): ?StreamProtocol => $this->protocol)->call($stream);
        $this->assertInstanceOf(SupportChatProtocol::class, $protocol);

        // A process that stops destroys the generator of the parts after the first part. A client that leaves does not (ChatControllerTest).
        $parts = (fn (): Generator => $this->parts($stream))->call($protocol);
        $this->assertSame('start', $parts->current()['type']);
        $this->assertSame(['conversationId' => $stored->id], $parts->current()['messageMetadata']);
        unset($parts);

        $this->assertLockIsFree($stored->id);
        $this->assertSame(0, $stored->messages()->count());
    }

    #[Test]
    public function after_a_turn_the_summary_job_is_on_the_ai_queue_and_a_script_can_make_the_summary_itself(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        SupportAgent::fake([self::AnswerText, self::AnswerText]);

        $stream = StreamQuestion::make()->handle($user, $this->question());
        iterator_to_array($stream, false);
        iterator_to_array(StreamQuestion::make()->handle($user, $this->question(conversationId: $stream->conversationId), queueSummary: false), false);

        Queue::assertPushedOn(AiQueue::Queue, SummarizeConversationJob::class, fn (SummarizeConversationJob $job): bool => $job->conversationId === $stream->conversationId);
        Queue::assertPushed(SummarizeConversationJob::class, 1);
    }

    /**
     * The lock can be taken: take() throws ConversationBusyException when a run holds it.
     */
    private function assertLockIsFree(string $conversationId): void
    {
        ConversationLock::take($conversationId)->release();
        $this->addToAssertionCount(1);
    }

    private function question(?int $tripId = null, ?string $conversationId = null): QuestionData
    {
        return QuestionData::fromArray(['question' => self::QUESTION, 'trip_id' => $tripId, 'conversation_id' => $conversationId]);
    }

    /**
     * The text of each message of the history that the agent of the prompt sent.
     *
     * @return list<string>
     */
    private function historyOf(AgentPrompt $prompt): array
    {
        $this->assertInstanceOf(SupportAgent::class, $prompt->agent);

        return array_map(fn ($message): string => (string) $message->content, [...$prompt->agent->messages()]);
    }
}
