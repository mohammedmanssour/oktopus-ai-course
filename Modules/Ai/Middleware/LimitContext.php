<?php

namespace Modules\Ai\Middleware;

use Closure;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;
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
 * characters of the step (ContextEstimate). It limits the step that is above the limit, so that step is still
 * sent: a step can be above the limit by what one step adds, and no later step makes the context larger.
 *
 * A step below the limit, the last step of the run, and a step without tools pass unchanged. A limited step is
 * recorded in LimitedRuns: the answer of the run is not complete, and the context inspector marks the step. The
 * middleware is before the context inspector, so the inspector records the step that the AI provider gets.
 */
final class LimitContext
{
    public const string Instruction = 'The context of this answer reached its limit, and you cannot call a tool in this step. Answer now with '
        .'the facts from the tool results that you have. Say in one sentence what you could not check.';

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

        return $next($step
            ->withToolChoice(ToolChoice::none)
            ->withMessages([...$step->messages, new StepInstruction('# Context limit'.PHP_EOL.PHP_EOL.self::Instruction)]));
    }
}
