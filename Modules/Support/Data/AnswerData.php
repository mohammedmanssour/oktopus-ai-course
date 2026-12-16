<?php

namespace Modules\Support\Data;

use Laravel\Ai\Responses\AgentResponse as SdkAgentResponse;
use Laravel\Ai\Responses\Data\ToolCall;
use MohammedManssour\DTO\Support\MapInto;

/**
 * The answer of the model to one question, with the tool calls it made to write it.
 */
class AnswerData extends AgentResponse
{
    public string $text;

    /**
     * The tool calls of the model, in the order it made them. The eval scores the tool and the arguments.
     *
     * @var list<ToolCallData>
     */
    #[MapInto(ToolCallData::class)]
    public array $tool_calls = [];

    /**
     * The step limit of the agent marks an answer at that limit as not complete.
     */
    public static function fromAgentResponse(SdkAgentResponse $response, ?int $maxSteps = null): static
    {
        return static::fromArray([
            'text' => $response->text,
            'tool_calls' => $response->toolCalls
                ->map(fn (ToolCall $toolCall): array => ['name' => $toolCall->name, 'arguments' => $toolCall->arguments])
                ->all(),
        ])->enrichWithMetaData($response, $maxSteps);
    }
}
