<?php

namespace Modules\Ai\Tests\Unit\Middleware;

use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\TextDelta;
use Modules\Ai\Actions\StoreContextStep;
use Modules\Ai\Middleware\InspectContext;
use Modules\Ai\Models\ContextStep;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class InspectContextTest extends TestCase
{
    use RefreshDatabase;

    private const string InvocationId = '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10';

    private const string Agent = 'Modules\Support\Agents\SupportAgent';

    /**
     * The inspector is off in the test environment (phpunit.xml): a test that runs an agent and does not refresh the
     * database would leave rows for the next test. The tests of the inspector turn it on.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['inspector.enabled' => true]);
    }

    #[Test]
    public function a_step_with_a_response_stores_one_row_with_the_tokens_the_tools_and_the_sizes(): void
    {
        $result = $this->inspector()->handle($this->step(number: 1), fn (): StepResult => new StepResult($this->response()));

        $this->assertSame(0, ContextStep::query()->count(), 'The row waits for the response.');

        $result->response();

        $row = ContextStep::query()->sole();
        $this->assertSame(self::InvocationId, $row->invocation_id);
        $this->assertSame(2, $row->step);
        $this->assertSame(self::Agent, $row->agent);
        $this->assertNull($row->user_id);
        $this->assertSame('claude-sonnet-5-5', $row->model);
        $this->assertFalse($row->is_final_step);
        $this->assertSame('tool_calls', $row->finish_reason);
        $this->assertNull($row->error);
        $this->assertSame([14633, 180, 0, 0], [$row->input_tokens, $row->output_tokens, $row->cache_read_tokens, $row->cache_write_tokens]);
        $this->assertSame([], $row->tools_offered);
        $this->assertSame(['ListTrips', 'ListTrips'], $row->tool_calls);
        $this->assertSame(['instructions' => 33, 'tool_definitions' => 0, 'output_schema' => 0, 'user_messages' => 19, 'assistant_messages' => 0, 'tool_results' => [], 'history_messages' => 0, 'history_tool_results' => 0, 'conversation_summary' => 0], $row->sizes);
    }

    #[Test]
    public function the_row_has_the_channel_and_the_task_that_the_agent_names(): void
    {
        $inspector = new InspectContext(self::Agent, null, 'driver-app', 'draft');

        $inspector->handle($this->step(), fn (): StepResult => new StepResult($this->response()))->response();

        $row = ContextStep::query()->sole();
        $this->assertSame(['driver-app', 'draft'], [$row->channel, $row->task]);
    }

    #[Test]
    public function an_agent_without_a_channel_and_a_task_stores_null(): void
    {
        $this->inspector()->handle($this->step(), fn (): StepResult => new StepResult($this->response()))->response();

        $row = ContextStep::query()->sole();
        $this->assertSame([null, null], [$row->channel, $row->task]);
    }

    #[Test]
    public function a_run_of_a_conversation_stores_the_conversation_its_turn_and_the_size_of_the_history(): void
    {
        $inspector = new InspectContext(self::Agent, conversationId: '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', turn: 3);
        $step = new PendingStep(
            number: 0,
            isFinalStep: false,
            provider: 'anthropic',
            model: 'claude-sonnet-5-5',
            instructions: 'You are the assistant of Oktopus.',
            messages: [new UserMessage('How much did I pay?'), new UserMessage('And in October?')],
            tools: [],
            schema: null,
            options: null,
            invocationId: self::InvocationId,
        );

        $inspector->handle($step, fn (): StepResult => new StepResult($this->response()))->response();

        $row = ContextStep::query()->sole();
        $this->assertSame('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', $row->conversation_id);
        $this->assertSame(3, $row->turn);
        $this->assertFalse($row->limited);
        $this->assertSame([19, 15], [$row->sizes['history_messages'], $row->sizes['user_messages']]);
    }

    #[Test]
    public function a_run_with_no_conversation_has_no_conversation_and_no_turn(): void
    {
        $this->inspector()->handle($this->step(), fn (): StepResult => new StepResult($this->response()))->response();

        $row = ContextStep::query()->sole();
        $this->assertNull($row->conversation_id);
        $this->assertNull($row->turn);
    }

    #[Test]
    public function the_inspector_passes_the_step_unchanged_and_returns_the_same_response(): void
    {
        $pending = $this->step();
        $passed = null;
        $response = $this->response();

        $result = $this->inspector()->handle($pending, function (PendingStep $step) use (&$passed, $response): StepResult {
            $passed = $step;

            return new StepResult($response);
        });

        $this->assertSame($pending, $passed);
        $this->assertSame($response, $result->response());
    }

    #[Test]
    public function a_streamed_step_stores_its_row_after_the_last_event_and_gives_the_loop_each_event_and_the_response(): void
    {
        $response = $this->response(FinishReason::Stop, toolCalls: []);
        $rowsDuringTheStream = [];

        $result = $this->inspector()->handle($this->step(), fn (): StepResult => new StepResult($this->stream(['You paid ', '1,992.91 AED.'], $response)));

        $events = [];

        foreach ($result as $event) {
            $events[] = $event;
            $rowsDuringTheStream[] = ContextStep::query()->count();
        }

        $this->assertTrue($result->streamed());
        $this->assertSame([0, 0], $rowsDuringTheStream);
        $this->assertSame('You paid 1,992.91 AED.', TextDelta::combine($events));
        $this->assertSame($response, $result->response());
        $this->assertSame('stop', ContextStep::query()->sole()->finish_reason);
    }

    #[Test]
    public function a_step_that_throws_stores_a_row_with_the_exception_and_the_exception_continues(): void
    {
        try {
            $this->inspector()->handle($this->step(), fn () => throw ProviderConnectionException::forProvider('anthropic'));
            $this->fail('The exception did not continue.');
        } catch (ProviderConnectionException) {
            $row = ContextStep::query()->sole();
            $this->assertSame(ProviderConnectionException::class, $row->error);
            $this->assertNull($row->finish_reason);
            $this->assertSame([0, 0], [$row->input_tokens, $row->output_tokens]);
            $this->assertSame(['instructions' => 33, 'tool_definitions' => 0, 'output_schema' => 0, 'user_messages' => 19, 'assistant_messages' => 0, 'tool_results' => [], 'history_messages' => 0, 'history_tool_results' => 0, 'conversation_summary' => 0], $row->sizes);
        }
    }

    #[Test]
    public function a_stream_that_throws_while_the_loop_reads_it_stores_a_row_with_the_exception(): void
    {
        $result = $this->inspector()->handle($this->step(), fn (): StepResult => new StepResult($this->failingStream()));

        try {
            iterator_to_array($result, false);
            $this->fail('The exception did not continue.');
        } catch (ProviderConnectionException) {
            $this->assertSame(ProviderConnectionException::class, ContextStep::query()->sole()->error);
        }
    }

    #[Test]
    public function a_stream_that_ends_without_a_response_stores_a_row_with_the_stream_error(): void
    {
        $result = $this->inspector()->handle($this->step(), fn (): StepResult => new StepResult($this->stream(['You paid'], null)));

        iterator_to_array($result, false);

        $this->assertNull($result->response());
        $this->assertSame(StreamErrorException::class, ContextStep::query()->sole()->error);
    }

    #[Test]
    public function a_stream_that_the_reader_stops_stores_no_row_for_the_step(): void
    {
        $result = $this->inspector()->handle($this->step(), fn (): StepResult => new StepResult($this->stream(['You paid ', '1,992.91 AED.'], $this->response())));

        foreach ($result as $event) {
            break;
        }

        unset($result);

        $this->assertSame(0, ContextStep::query()->count());
    }

    #[Test]
    public function an_error_of_the_store_is_reported_and_the_step_continues(): void
    {
        Exceptions::fake();
        StoreContextStep::mock()->shouldReceive('handle')->once()->andThrow(new RuntimeException('The database is down.'));
        $response = $this->response();

        $result = $this->inspector()->handle($this->step(), fn (): StepResult => new StepResult($response));

        $this->assertSame($response, $result->response());
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The database is down.');
    }

    #[Test]
    public function with_the_inspector_off_no_row_is_stored(): void
    {
        config(['inspector.enabled' => false]);

        $this->inspector()->handle($this->step(), fn (): StepResult => new StepResult($this->response()))->response();

        $this->assertSame(0, ContextStep::query()->count());
    }

    #[Test]
    public function the_row_has_the_time_of_the_step(): void
    {
        $this->inspector()->handle($this->step(), function (): StepResult {
            usleep(20_000);

            return new StepResult($this->response());
        })->response();

        $this->assertGreaterThanOrEqual(20, ContextStep::query()->sole()->duration_ms);
    }

    private function inspector(): InspectContext
    {
        return new InspectContext(self::Agent);
    }

    private function step(int $number = 0): PendingStep
    {
        return new PendingStep(
            number: $number,
            isFinalStep: false,
            provider: 'anthropic',
            model: 'claude-sonnet-5-5',
            instructions: 'You are the assistant of Oktopus.',
            messages: [new UserMessage('How much did I pay?')],
            tools: [],
            schema: null,
            options: null,
            invocationId: self::InvocationId,
        );
    }

    /**
     * @param  list<ToolCall>|null  $toolCalls
     */
    private function response(FinishReason $finishReason = FinishReason::ToolCalls, ?array $toolCalls = null): StepResponse
    {
        return new StepResponse(
            '',
            $toolCalls ?? [new ToolCall('call-1', 'ListTrips', ['page' => 2]), new ToolCall('call-2', 'ListTrips', ['page' => 3])],
            $finishReason,
            new TextUsage(14633, 180, 0, 0),
            new Meta('anthropic', 'claude-sonnet-5-5'),
        );
    }

    /**
     * The stream of a step: one text delta for each part, then the response as the return value.
     *
     * @param  list<string>  $parts
     * @return Generator<int, StreamEvent, mixed, ?StepResponse>
     */
    private function stream(array $parts, ?StepResponse $response): Generator
    {
        foreach ($parts as $index => $part) {
            yield new TextDelta('event-'.$index, 'message-1', $part, time());
        }

        return $response;
    }

    /**
     * @return Generator<int, StreamEvent, mixed, ?StepResponse>
     */
    private function failingStream(): Generator
    {
        yield new TextDelta('event-1', 'message-1', 'You paid', time());

        throw ProviderConnectionException::forProvider('anthropic');
    }
}
