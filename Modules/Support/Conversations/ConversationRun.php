<?php

namespace Modules\Support\Conversations;

use Modules\Support\Enums\ConversationStop;

/**
 * One run of a conversation script: the result of each turn that ran, and the reason when the run ended before
 * the last turn of the script.
 */
final readonly class ConversationRun
{
    /**
     * @param  string  $conversationId  the id of the conversation: the rows of the context inspector have it
     * @param  list<TurnResult>  $turns  the turns that ran, in their sequence
     * @param  int  $scriptTurns  the turns that the run was asked for
     * @param  ?ConversationStop  $stop  why the run ended early; null for a run that reached its last turn
     * @param  ?string  $stopMessage  the message of the exception that ended the run, as the user of the chat gets it
     */
    public function __construct(
        public string $conversationId,
        public array $turns,
        public int $scriptTurns,
        public ?ConversationStop $stop = null,
        public ?string $stopMessage = null,
    ) {}

    /**
     * The number of the last turn that ran. Zero when the first turn did not run.
     */
    public function lastTurn(): int
    {
        return count($this->turns);
    }

    public function steps(): int
    {
        return array_sum(array_map(fn (TurnResult $turn): int => $turn->answer->meta->steps, $this->turns));
    }

    public function inputTokens(): int
    {
        return array_sum(array_map(fn (TurnResult $turn): int => $turn->answer->meta->input_tokens, $this->turns));
    }

    /**
     * The input tokens of the turns that the AI provider read from the prompt cache: a part of inputTokens().
     */
    public function cacheReadTokens(): int
    {
        return array_sum(array_map(fn (TurnResult $turn): int => $turn->answer->meta->cache_read_tokens ?? 0, $this->turns));
    }

    /**
     * The input tokens of the turns that the AI provider wrote to the prompt cache: a part of inputTokens().
     */
    public function cacheWriteTokens(): int
    {
        return array_sum(array_map(fn (TurnResult $turn): int => $turn->answer->meta->cache_write_tokens ?? 0, $this->turns));
    }

    public function outputTokens(): int
    {
        return array_sum(array_map(fn (TurnResult $turn): int => $turn->answer->meta->output_tokens, $this->turns));
    }

    /**
     * The requests for a conversation summary in the run, stored or refused, in the sequence of the turns.
     *
     * @return list<SummaryAttempt>
     */
    public function summaries(): array
    {
        return array_values(array_filter(array_map(fn (TurnResult $turn): ?SummaryAttempt => $turn->summary, $this->turns)));
    }

    /**
     * The characters of the history that compaction removed, in the first step of each turn.
     */
    public function removedCharacters(): int
    {
        return array_sum(array_map(fn (TurnResult $turn): int => $turn->removedCharacters, $this->turns));
    }

    /**
     * The input tokens of the largest step of the run.
     */
    public function largestStepInputTokens(): int
    {
        return $this->turns === [] ? 0 : max(array_map(fn (TurnResult $turn): int => $turn->largestStepInputTokens, $this->turns));
    }
}
