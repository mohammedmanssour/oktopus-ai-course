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
 * The tool results of the kept turns have a maximum of characters (ADR 0024). A turn can read much data: one
 * question read 14 trips, one call for each trip, and the next turns sent the 14 results again. Above the maximum,
 * the results of the oldest kept turn get the one line first, then the results of the next one. The answers of
 * the kept turns stay, so a follow-up question still has them. The results of the current turn always stay.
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
     * @param  ?int  $maxKeptResultCharacters  the most characters of the tool results of the kept turns; null for no maximum
     */
    public function __construct(
        private readonly int $keepTurns,
        private readonly ?string $summary = null,
        private readonly int $summaryThroughTurn = 0,
        private readonly ?int $maxKeptResultCharacters = null,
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
     * The messages that a step sends: the summary, the old turns without their tool results, the kept turns with their
     * tool results up to the maximum, and the current turn.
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
        $withoutResults = $this->keptTurnsWithoutResults($turns, $oldTurns);

        foreach (array_slice($turns, $summarized) as $index => $turn) {
            $isOld = $summarized + $index < $oldTurns || isset($withoutResults[$summarized + $index]);

            foreach ($turn as $message) {
                $compacted[] = $isOld && $message instanceof ToolResultMessage ? self::withoutResults($message) : $message;
            }
        }

        return $compacted;
    }

    /**
     * The kept turns whose tool results get the one line, so that the results of the kept turns are below the
     * maximum: the oldest first. The keys are the indexes of the turns.
     *
     * @param  list<non-empty-list<Message>>  $turns
     * @return array<int, true>
     */
    private function keptTurnsWithoutResults(array $turns, int $oldTurns): array
    {
        if ($this->maxKeptResultCharacters === null) {
            return [];
        }

        $sizes = [];

        for ($index = $oldTurns; $index < count($turns) - 1; $index++) {
            $sizes[$index] = self::resultCharacters($turns[$index]);
        }

        $withoutResults = [];

        foreach ($sizes as $index => $size) {
            if (array_sum($sizes) <= $this->maxKeptResultCharacters) {
                break;
            }

            if ($size > 0) {
                $withoutResults[$index] = true;
                $sizes[$index] = 0;
            }
        }

        return $withoutResults;
    }

    /**
     * The characters of the tool results of one turn.
     *
     * @param  list<Message>  $turn
     */
    private static function resultCharacters(array $turn): int
    {
        $characters = 0;

        foreach ($turn as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    $characters += mb_strlen($result->text());
                }
            }
        }

        return $characters;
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
