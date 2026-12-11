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

    /** The tokens the model read: the instructions and the prompt. */
    public int $input_tokens;

    /** The tokens the model wrote. */
    public int $output_tokens;

    /** False when the answer stopped at the output limit, in the middle of the text. */
    public bool $is_complete;

    public static function fromAgentResponse(SdkAgentResponse $response): static
    {
        return static::fromArray([
            'model' => $response->meta->model,
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
            'is_complete' => $response->steps->doesntContain(fn (Step $step): bool => $step->finishReason === FinishReason::Length),
        ]);
    }
}
