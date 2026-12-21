<?php

namespace Modules\Ai\Middleware;

use Closure;
use Illuminate\Support\Collection;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\ToolChoice;
use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Context\LimitedRuns;
use Modules\Ai\Context\StepInstruction;

/**
 * Ends a run whose context grew above the context limit: the model writes its answer in this step, with the facts
 * that it has, and it calls no tool.
 *
 * A turn can start below the limit and pass it inside the run: each tool result goes into the context of each
 * later step. The check before the run cannot see that. A refused step in the middle of a stream is an error for
 * the user, so the guard does what AnswerOnTheLastStep does at the step limit: the tool choice "none", and one
 * paragraph after the last message of the step (StepInstruction, ADR 0025). The instructions stay the same, so the
 * step reads them from the prompt cache. The step keeps its tool definitions: the AI provider refuses a
 * request that has tool results and no tools.
 *
 * The limit is a number of input tokens for one step, and the guard compares it with the estimate from the
 * characters of the step (ContextEstimate). It limits the step that is above the limit, and that step is still
 * sent. So the guard makes that step fit (ADR 0022, the note of ADR 0025): the tool results of the step before it
 * get one line in place of their text, the last result first, until the estimate is at or below the limit. One step
 * can call a tool many times: one question read 14 trips, and its second step was 15,588 tokens against a limit of
 * 12,000. The model answers from the results that stay, and the line tells it which data it did not get. The
 * results of earlier steps and of the history stay: CompactConversation decides them. No later step makes the
 * context larger.
 *
 * A step below the limit, the last step of the run, and a step without tools pass unchanged. A limited step is
 * recorded in LimitedRuns: the answer of the run is not complete, and the context inspector marks the step. The
 * middleware is before the context inspector, so the inspector records the step that the AI provider gets.
 */
final class LimitContext
{
    public const string Instruction = 'The context of this answer reached its limit, and you cannot call a tool in this step. Answer now with '
        .'the facts from the tool results that you have. Say in one sentence what you could not check.';

    public const string NotSentResult = 'This tool result was not sent, because the context of this answer reached its limit. Tell the user which data '
        .'you could not read.';

    /**
     * @param  int  $limit  the most input tokens of one step
     */
    public function __construct(private readonly int $limit) {}

    public function handle(PendingStep $step, Closure $next): StepResult
    {
        if ($step->isFinalStep || $step->tools === [] || ContextEstimate::tokens(ContextSizes::of($step)) <= $this->limit) {
            return $next($step);
        }

        app(LimitedRuns::class)->mark($step->invocationId, $step->number);

        return $next($this->fit($step
            ->withToolChoice(ToolChoice::none)
            ->withMessages([...$step->messages, new StepInstruction('# Context limit'.PHP_EOL.PHP_EOL.self::Instruction)])));
    }

    /**
     * The limited step with an estimate at or below the limit, when the tool results of the step before it can give
     * that: each of them, from the last one, gets the one line in place of its text until the step fits. The id of a
     * result stays, because it pairs the result with its tool call. A result that is shorter than the line stays.
     */
    private function fit(PendingStep $step): PendingStep
    {
        $messages = array_values($step->messages);
        $index = count($messages) - 2;
        $message = $messages[$index] ?? null;

        if (! $message instanceof ToolResultMessage) {
            return $step;
        }

        $results = $message->toolResults->values()->all();

        for ($last = count($results) - 1; $last >= 0 && ContextEstimate::tokens(ContextSizes::of($step)) > $this->limit; $last--) {
            $result = $results[$last];

            if (mb_strlen($result->text()) <= mb_strlen(self::NotSentResult)) {
                continue;
            }

            $results[$last] = new ToolResult($result->id, $result->name, $result->arguments, self::NotSentResult, $result->resultId, $result->denied, $result->failed);
            $messages[$index] = new ToolResultMessage(new Collection($results));
            $step = $step->withMessages($messages);
        }

        return $step;
    }
}
