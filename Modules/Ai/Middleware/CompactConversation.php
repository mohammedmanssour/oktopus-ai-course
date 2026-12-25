<?php

namespace Modules\Ai\Middleware;

use Closure;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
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
 * A stored conversation is read from the first turn that the summary does not cover (ADR 0026): the turns that
 * the summary covers are not in the messages, and the summary is the first message. $firstTurn is the number of the
 * first turn of the messages, so the middleware never counts a turn of the history as a turn of the summary.
 *
 * compact() is a function of the messages, the summary, and the count of kept turns only. So each step of a turn
 * gets the same start, and the check of the context limit before the stream (ContextLimit) measures the messages
 * that the first step sends. The SDK gives the middleware the whole history in each step: withMessages() changes the
 * messages of this step only.
 *
 * A prompt can hold a block of documents that code retrieved for its question, such as the help articles of a
 * question (ADR 0034). The SDK stores the prompt with the block, so each later turn would send the documents of each
 * earlier turn again. With $earlierPrompt, the prompt of each turn before the current turn passes through that
 * function, which makes the block one line. This applies to the kept turns too: the answer of a kept turn stays, and
 * a new question gets its own documents. The prompt of the current turn never changes. The function must give the
 * same text for the same prompt, so compact() stays a function of its input.
 *
 * A tool result can hold documents too, such as the result of a search of the help articles (ADR 0042). With
 * $earlierResult, each tool result of a turn before the current turn passes through that function, with the name of
 * its tool. The function gives the text that the step sends, or the same text for no change. It applies to the kept
 * turns, as $earlierPrompt does, and to the old turns: there the text that it changed stays, in place of the line of
 * a removed result. The function must give a short text, such as one line that names the documents. The results of
 * the current turn never change.
 *
 * A history that compaction does not change passes unchanged. The middleware records the characters of the history
 * that it removed (CompactedSteps), so the context inspector shows them. The summary that it adds has its own column
 * in the inspector, and it is not subtracted. The turns that a stored conversation did not read are not counted:
 * they were never in the messages.
 */
final class CompactConversation
{
    public const string RemovedResult = 'This tool result was removed to keep the conversation short. Call the tool again if you need its data.';

    /**
     * @param  int  $keepTurns  the newest turns of the history that stay whole
     * @param  ?string  $summary  the block of the conversation summary, or null
     * @param  int  $summaryThroughTurn  the last turn that the summary covers, from 1
     * @param  ?int  $maxKeptResultCharacters  the most characters of the tool results of the kept turns; null for no maximum
     * @param  int  $firstTurn  the number of the first turn of the messages, from 1
     * @param  ?Closure(string): string  $earlierPrompt  makes the prompt of an earlier turn smaller; null for no change
     * @param  ?Closure(string, string): string  $earlierResult  makes a tool result of an earlier turn smaller, from the name of its tool and its text; null for no change
     */
    public function __construct(
        private readonly int $keepTurns,
        private readonly ?string $summary = null,
        private readonly int $summaryThroughTurn = 0,
        private readonly ?int $maxKeptResultCharacters = null,
        private readonly int $firstTurn = 1,
        private readonly ?Closure $earlierPrompt = null,
        private readonly ?Closure $earlierResult = null,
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
            self::characters($step->messages) - self::characters($messages),
            $this->summarizedTurns($messages) > 0 ? $this->summaryThroughTurn : null,
        );

        return $next($step->withMessages($messages));
    }

    /**
     * The messages that a step sends: the summary, the old turns without their tool results, the kept turns with their
     * tool results up to the maximum, and the current turn. The prompt of each turn before the current turn is the
     * text that $earlierPrompt gives.
     *
     * @param  array<int, Message>  $messages  the history, the prompt of the current turn, and the messages of its run
     * @return list<Message>
     */
    public function compact(array $messages): array
    {
        $turns = Turns::of($messages);

        // The last turn is the current turn. The kept turns are the newest turns before it. Each turn before them is old.
        $oldTurns = max(0, count($turns) - 1 - $this->keepTurns);
        // The turns of these messages that the summary covers. The turns before $firstTurn are not in the messages.
        $summarized = $this->summary === null ? 0 : min(max(0, $this->summaryThroughTurn - $this->firstTurn + 1), $oldTurns);
        $compacted = $this->summary !== null && ($summarized > 0 || $this->firstTurn > 1) ? [new SummaryMessage($this->summary)] : [];
        $withoutResults = $this->keptTurnsWithoutResults($turns, $oldTurns);

        foreach (array_slice($turns, $summarized) as $index => $turn) {
            $isOld = $summarized + $index < $oldTurns || isset($withoutResults[$summarized + $index]);
            $isEarlier = $summarized + $index < count($turns) - 1;

            foreach ($turn as $message) {
                $compacted[] = match (true) {
                    $isEarlier && $message instanceof ToolResultMessage => $this->earlierResults($message, $isOld),
                    $isEarlier && Turns::starts($message) => $this->earlierPrompt($message),
                    default => $message,
                };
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
     * The characters of the history in these messages, without the summary: the inspector records the summary in its
     * own column, so the removed characters are what the step did not send of the history that it got.
     *
     * @param  array<int, Message>  $messages
     */
    private static function characters(array $messages): int
    {
        $sizes = ContextSizes::measure(null, [], $messages);

        return $sizes->total() - $sizes->conversationSummary;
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
     * The prompt of an earlier turn, as $earlierPrompt makes it. A prompt that the function does not change is the
     * same object, so a history with no block passes unchanged. The SDK reads a stored prompt as a Message, and as
     * a UserMessage only when it has attachments: the attachments stay.
     */
    private function earlierPrompt(Message $message): Message
    {
        if ($this->earlierPrompt === null) {
            return $message;
        }

        $content = ($this->earlierPrompt)((string) $message->content);

        return match (true) {
            $content === $message->content => $message,
            $message instanceof UserMessage => new UserMessage($content, $message->attachments),
            default => new Message($message->role, $content),
        };
    }

    /**
     * The tool results of a turn before the current turn. A result that $earlierResult changes gets that text. Each
     * other result of an old turn gets the one line of a removed result, and each other result of a kept turn stays.
     * The id of each result stays: it pairs the result with its tool call. A message with no changed result is the
     * same object, so a history that compaction does not change passes unchanged.
     */
    private function earlierResults(ToolResultMessage $message, bool $isOld): ToolResultMessage
    {
        $changed = false;

        $results = $message->toolResults->map(function (ToolResult $result) use ($isOld, &$changed): ToolResult {
            $text = $this->earlierResult === null ? $result->text() : ($this->earlierResult)($result->name, $result->text());

            if ($text === $result->text() && (! $isOld || $text === self::RemovedResult)) {
                return $result;
            }

            $changed = true;

            return new ToolResult(
                $result->id,
                $result->name,
                $result->arguments,
                $text === $result->text() ? self::RemovedResult : $text,
                $result->resultId,
                $result->denied,
                $result->failed,
            );
        });

        return $changed ? new ToolResultMessage($results) : $message;
    }
}
