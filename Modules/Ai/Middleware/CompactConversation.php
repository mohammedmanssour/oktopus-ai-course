<?php

namespace Modules\Ai\Middleware;

use Closure;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolResult;
use Modules\Ai\Context\CompactedSteps;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Context\SummaryMessage;
use Modules\Ai\Context\Turns;

/**
 * Makes the history of a conversation smaller in each step, in two stages (ADR 0023):
 *
 * 1. Each tool result of a turn older than the kept turns gets one line in place of its text. The tool call stays
 *    with its name and its arguments, so the model knows what it read, and how to read it again. No model writes
 *    anything in this stage, so it invents nothing.
 * 2. With a conversation summary, the turns that the summary covers are not sent. The summary is the first message.
 *
 * The kept turns are the newest turns of the history. They and the current turn stay whole: a follow-up question,
 * such as "and the one before it?", needs them. The middleware changes the text of a result, and it never removes
 * one message of a pair: the AI provider refuses a tool call without its result.
 *
 * compact() is a function of the messages, the summary, and the count of kept turns only. So each step of a turn
 * gets the same start, and the check of the context limit before the stream (ContextLimit) measures the messages
 * that the first step sends. The SDK gives the middleware the whole history in each step: withMessages() changes the
 * messages of this step only.
 *
 * A history that compaction does not change passes unchanged. The middleware records the characters that it
 * removed (CompactedSteps), so the context inspector shows them.
 */
final class CompactConversation
{
    public const string RemovedResult = 'This tool result was removed to keep the conversation short. Call the tool again if you need its data.';

    /**
     * @param  int  $keepTurns  the newest turns of the history that stay whole
     * @param  ?string  $summary  the block of the conversation summary, or null
     * @param  int  $summaryThroughTurn  the last turn that the summary covers, from 1
     */
    public function __construct(
        private readonly int $keepTurns,
        private readonly ?string $summary = null,
        private readonly int $summaryThroughTurn = 0,
    ) {}

    public function handle(PendingStep $step, Closure $next): StepResult
    {
        $messages = $this->compact($step->messages);

        if ($messages === array_values($step->messages)) {
            return $next($step);
        }

        app(CompactedSteps::class)->record(
            $step->invocationId,
            $step->number,
            ContextSizes::measure(null, [], $step->messages)->total() - ContextSizes::measure(null, [], $messages)->total(),
            $this->summarizedTurns($messages) > 0 ? $this->summaryThroughTurn : null,
        );

        return $next($step->withMessages($messages));
    }

    /**
     * The messages that a step sends: the summary, the old turns without their tool results, the kept turns, and the
     * current turn.
     *
     * @param  array<int, Message>  $messages  the history, the prompt of the current turn, and the messages of its run
     * @return list<Message>
     */
    public function compact(array $messages): array
    {
        $turns = Turns::of($messages);

        // The last turn is the current turn. The kept turns are the newest turns before it. Each turn before them is old.
        $oldTurns = max(0, count($turns) - 1 - $this->keepTurns);
        $summarized = $this->summary === null ? 0 : min($this->summaryThroughTurn, $oldTurns);
        $compacted = $summarized > 0 ? [new SummaryMessage($this->summary)] : [];

        foreach (array_slice($turns, $summarized) as $index => $turn) {
            $isOld = $summarized + $index < $oldTurns;

            foreach ($turn as $message) {
                $compacted[] = $isOld && $message instanceof ToolResultMessage ? self::withoutResults($message) : $message;
            }
        }

        return $compacted;
    }

    /**
     * The count of turns that the summary replaces in these messages.
     *
     * @param  list<Message>  $messages
     */
    private function summarizedTurns(array $messages): int
    {
        return ($messages[0] ?? null) instanceof SummaryMessage ? $this->summaryThroughTurn : 0;
    }

    /**
     * The same tool results, each with the one line in place of its text. The id of each result stays: it pairs
     * the result with its tool call.
     */
    private static function withoutResults(ToolResultMessage $message): ToolResultMessage
    {
        return new ToolResultMessage($message->toolResults->map(fn (ToolResult $result): ToolResult => new ToolResult(
            $result->id,
            $result->name,
            $result->arguments,
            self::RemovedResult,
            $result->resultId,
            $result->denied,
            $result->failed,
        )));
    }
}
