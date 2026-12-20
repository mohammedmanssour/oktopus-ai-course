<?php

namespace Modules\Ai\Middleware;

use Closure;
use Generator;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Modules\Ai\Actions\StoreContextStep;
use Modules\Ai\Context\ContextSizes;
use Throwable;

/**
 * The context inspector (ADR 0018). It records one row for each step of an agent: the tokens, the time, the tools
 * that the model had and called, and the characters of each part of the context (ContextSizes). It only reads
 * the step: it changes nothing that the AI provider gets.
 *
 * The agent names the channel and the task of its run, when it has them. They select the tool set (ADR 0020), so
 * ai:context:runs gives the cost of each tool set. A run that continues a conversation names the conversation and
 * its turn, so ai:context:conversation prints a conversation turn by turn.
 *
 * It is the last middleware of the agent, so it measures the step after each other middleware changed it: the
 * step that the AI provider gets. An inspector before AnswerOnTheLastStep would record a step that the AI
 * provider never got.
 *
 * When the row is stored:
 * - A step with a response: in then() of the step result, when the response is complete. In a stream, that is
 *   after the last event of the step. The tools of the step run after it.
 * - A step that throws: a row with the class of the exception, and the exception continues. In a direct run the
 *   exception comes from $next. In a stream it comes while the loop reads the events, after $next returned, so
 *   the inspector gives the loop a copy of the stream that it watches.
 * - A stream that the client stops: each step that ended has its row. The step in progress has none.
 *
 * The inspector must never fail a run. An error of the store is reported, and the answer continues.
 */
final class InspectContext
{
    /**
     * @param  class-string  $agent  the agent of the run: the middleware does not get it from the step
     * @param  ?int  $userId  the user whose data the tools read, or null
     * @param  ?string  $channel  the app of the run, as the value of the channel: the Ai module does not know the enum
     * @param  ?string  $task  what the run writes, such as `answer` or `draft`
     * @param  ?string  $conversationId  the conversation that the run continues, or null
     * @param  ?int  $turn  the number of the turn of the conversation, from 1
     */
    public function __construct(
        private readonly string $agent,
        private readonly ?int $userId = null,
        private readonly ?string $channel = null,
        private readonly ?string $task = null,
        private readonly ?string $conversationId = null,
        private readonly ?int $turn = null,
    ) {}

    public function handle(PendingStep $step, Closure $next): StepResult
    {
        if (! config('inspector.enabled')) {
            return $next($step);
        }

        $sizes = ContextSizes::of($step);
        $started = hrtime(true);

        try {
            $result = $next($step);
        } catch (Throwable $exception) {
            $this->store($step, $sizes, $started, error: $exception::class);

            throw $exception;
        }

        $result->then(fn (StepResponse $response) => $this->store($step, $sizes, $started, response: $response));

        if (! $result->streamed()) {
            return $result;
        }

        return new StepResult($this->watch($result, $step, $sizes, $started), $result->step, $result->context, $result->startedAt);
    }

    /**
     * Gives each event of the stream to the loop, and records a stream that throws or that ends without a
     * response. The generator returns the response, so the loop gets the same result as from the inner stream.
     *
     * @return Generator<int, StreamEvent, mixed, ?StepResponse>
     */
    private function watch(StepResult $result, PendingStep $step, ContextSizes $sizes, int $started): Generator
    {
        try {
            foreach ($result as $event) {
                yield $event;
            }
        } catch (Throwable $exception) {
            $this->store($step, $sizes, $started, error: $exception::class);

            throw $exception;
        }

        $response = $result->response();

        if ($response === null) {
            // The provider sent an error event in place of a response. The loop throws StreamErrorException next.
            $this->store($step, $sizes, $started, error: StreamErrorException::class);
        }

        return $response;
    }

    /**
     * @param  ?class-string<Throwable>  $error
     */
    private function store(PendingStep $step, ContextSizes $sizes, int $started, ?StepResponse $response = null, ?string $error = null): void
    {
        try {
            StoreContextStep::make()->handle(
                $step,
                $this->agent,
                $this->userId,
                $sizes,
                intdiv(hrtime(true) - $started, 1_000_000),
                $response,
                $error,
                $this->channel,
                $this->task,
                $this->conversationId,
                $this->turn,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
