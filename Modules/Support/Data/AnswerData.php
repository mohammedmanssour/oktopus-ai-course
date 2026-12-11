<?php

namespace Modules\Support\Data;

use Laravel\Ai\Responses\AgentResponse as SdkAgentResponse;

/**
 * The answer of the model to one question.
 */
class AnswerData extends AgentResponse
{
    public string $text;

    public static function fromAgentResponse(SdkAgentResponse $response): static
    {
        return static::fromArray([
            'text' => $response->text,
        ])->enrichWithMetaData($response);
    }
}
