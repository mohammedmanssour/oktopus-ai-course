<?php

namespace Modules\Ai\Middleware;

use Closure;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;
use Laravel\Ai\ToolChoice;
use Modules\Ai\Context\StepInstruction;

/**
 * Makes the model write its answer on the last step of a run, with the facts it has, in place of a tool call
 * that the SDK refuses.
 *
 * The SDK stops a run at the step limit of the agent. On the last step it does not run a tool call: it ends the
 * run, and the text of the answer is the text of that step. A model that asks for a tool on the last step writes
 * little or no text in it, so the user gets an empty answer. This middleware gives the model no tool on the last
 * step (the tool choice "none"), and adds one paragraph after the last message of that step: answer now, and say
 * what you could not check.
 *
 * The paragraph is a StepInstruction after the tool results, not a part of the instructions (ADR 0025). The
 * instructions stay the same in each step, so the last step reads them from the prompt cache. And with the
 * paragraph at the end of the instructions, claude-sonnet-5-5 wrote an empty answer in 3 runs of 3.
 *
 * A step before the last one, and a run without tools, pass unchanged.
 */
final class AnswerOnTheLastStep
{
    public const string Instruction = 'This is the last step of this answer, and you cannot call a tool in it. Answer now with the facts '
        .'from the tool results that you have. Say in one sentence what you could not check.';

    public function handle(PendingStep $step, Closure $next): StepResult
    {
        if (! $step->isFinalStep || $step->tools === []) {
            return $next($step);
        }

        return $next($step
            ->withToolChoice(ToolChoice::none)
            ->withMessages([...$step->messages, new StepInstruction('# Last step'.PHP_EOL.PHP_EOL.self::Instruction)]));
    }
}
