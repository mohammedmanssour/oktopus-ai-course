<?php

namespace Modules\Support\Conversations;

use Laravel\Ai\Responses\Data\Step;
use Modules\Support\Data\AnswerData;

/**
 * What one turn of a conversation script gave: the answer, and the tokens of its run. The input tokens of the
 * first step are the size of the context at the start of the turn: the instructions, the tool definitions, the
 * history, and the prompt.
 */
final readonly class TurnResult
{
    /**
     * @param  int  $turn  the number of the turn, from 1
     * @param  int  $firstStepInputTokens  the input tokens of the first step of the run
     * @param  int  $largestStepInputTokens  the input tokens of the largest step of the run
     * @param  float  $contextShare  the share of the context limit that the context uses after the turn (ContextLimit)
     */
    public function __construct(
        public int $turn,
        public AnswerData $answer,
        public int $firstStepInputTokens,
        public int $largestStepInputTokens,
        public float $contextShare = 0.0,
    ) {}

    /**
     * @param  iterable<int, Step>  $steps  the steps of the run of the turn
     */
    public static function of(int $turn, AnswerData $answer, iterable $steps, float $contextShare = 0.0): self
    {
        $inputs = [];

        foreach ($steps as $step) {
            $inputs[] = $step->usage->inputTokens;
        }

        return new self($turn, $answer, $inputs[0] ?? 0, $inputs === [] ? 0 : max($inputs), $contextShare);
    }

    /**
     * True when the context is above the soft threshold after the turn: the client warns the user.
     */
    public function isAlmostFull(): bool
    {
        return ContextLimit::isAlmostFull($this->contextShare);
    }

    /**
     * The names of the tools that the model called in the turn, each one time, in the order of the first call.
     *
     * @return list<string>
     */
    public function tools(): array
    {
        return array_values(array_unique(array_map(fn ($toolCall): string => $toolCall->name, $this->answer->tool_calls)));
    }
}
