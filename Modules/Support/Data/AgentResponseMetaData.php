<?php

namespace Modules\Support\Data;

use Laravel\Ai\Responses\AgentResponse as SdkAgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Step;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * What every answer of an agent carries, whatever the agent returns: the model that answered and what the
 * AI provider counted for it.
 */
class AgentResponseMetaData
{
    use AsDTO;

    /** The model that answered, as the AI provider names it. */
    public string $model;

    /** The tokens the model read, in all steps: the instructions, the prompt, and the tool calls and results. */
    public int $input_tokens;

    /** The tokens the model wrote, in all steps. */
    public int $output_tokens;

    /** False when the answer stopped at the output limit, in the middle of the text. */
    public bool $is_complete;

    /** The requests to the AI provider that the answer took: one, plus one for each round of tool calls. */
    public int $steps = 1;

    /** The tool calls of the model, in all steps. */
    public int $tool_calls = 0;

    public static function fromAgentResponse(SdkAgentResponse $response): static
    {
        return static::fromArray([
            'model' => $response->meta->model,
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
            'is_complete' => $response->steps->doesntContain(fn (Step $step): bool => $step->finishReason === FinishReason::Length),
            'steps' => max(1, $response->steps->count()),
            'tool_calls' => $response->toolCalls->count(),
        ]);
    }
}
