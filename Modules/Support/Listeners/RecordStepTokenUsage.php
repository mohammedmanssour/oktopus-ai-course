<?php

namespace Modules\Support\Listeners;

use Laravel\Ai\Events\StepCompleted;
use Modules\Ai\Support\BudgetTokens;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Agents\SupportAgent;

/**
 * Counts the tokens of one step in the daily token budget of a user, when the step ends (RecordTokenUsage).
 *
 * The AI provider bills a step when the step ends, and the SDK dispatches StepCompleted at that moment, in a direct
 * answer and in a stream. So the count does not depend on the end of the run: a stream that the user closed, and a
 * run that failed on a later step, keep the tokens of each step that ended. A step that did not end has no event:
 * the count of a stopped run is low by one step at most.
 *
 * The input tokens count at their price (BudgetTokens, ADR 0025): a token that the AI provider read from the prompt
 * cache counts as a small share of an input token, and a token that it wrote counts as more than one.
 *
 * It counts only a SupportAgent that names a user for its budget (countsTokensFor()). A draft answer, an eval, and
 * each other agent name nobody, and they use no budget. The listener is not queued: the budget check of the next
 * question must read the count.
 */
class RecordStepTokenUsage
{
    public function __construct(private readonly BudgetTokens $budgetTokens) {}

    public function handle(StepCompleted $event): void
    {
        $user = $event->agent instanceof SupportAgent ? $event->agent->tokenUser() : null;

        if ($user === null) {
            return;
        }

        RecordTokenUsage::make()->handle(
            $user,
            $this->budgetTokens->inputTokens($event->model, $event->response->usage),
            $event->response->usage->outputTokens,
        );
    }
}
