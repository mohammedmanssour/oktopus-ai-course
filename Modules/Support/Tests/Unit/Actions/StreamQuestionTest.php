<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolResult;
use Mockery;
use Modules\Ai\Models\ContextStep;
use Modules\Support\Actions\LogAnswer;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Actions\StreamQuestion;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\QuestionData;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StreamQuestionTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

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

    private function question(?int $tripId = null): QuestionData
    {
        return QuestionData::fromArray(['question' => self::QUESTION, 'trip_id' => $tripId]);
    }
}
