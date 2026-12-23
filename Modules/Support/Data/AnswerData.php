<?php

namespace Modules\Support\Data;

use Laravel\Ai\Responses\AgentResponse as SdkAgentResponse;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Support\HelpArticles\AnswerSources;
use Modules\Users\Enums\Channel;
use MohammedManssour\DTO\Support\MapInto;

/**
 * The answer of the model to one question, with the tool calls it made to write it.
 */
class AnswerData extends AgentResponse
{
    /** The text of the answer. For a direct answer, the text has no source line: `sources` has them. */
    public string $text;

    /**
     * The tool calls of the model, in the order it made them. The eval scores the tool and the arguments.
     *
     * @var list<ToolCallData>
     */
    #[MapInto(ToolCallData::class)]
    public array $tool_calls = [];

    /**
     * The help articles that the answer names and that its reader can open (AnswerSources, ADR 0035).
     *
     * @var list<SourceData>
     */
    #[MapInto(SourceData::class)]
    public array $sources = [];

    /**
     * The slugs that the answer names and that no help article for its reader has. They are never shown.
     *
     * @var list<string>
     */
    public array $unknown_sources = [];

    /**
     * The step limit of the agent marks an answer at that limit as not complete.
     *
     * With the channel of the reader of a direct answer, the source lines of the text become `sources`: a direct
     * answer goes to a rider or a driver, who never reads a marker. Without it, the text keeps its lines: an admin
     * reads a draft answer with its markers, and removes them before the answer is sent.
     */
    public static function fromAgentResponse(SdkAgentResponse $response, ?int $maxSteps = null, ?Channel $reader = null): static
    {
        $sources = $reader === null ? null : AnswerSources::read($response->text, $reader);

        return static::fromArray([
            'text' => $sources === null ? $response->text : $sources->text,
            'tool_calls' => $response->toolCalls
                ->map(fn (ToolCall $toolCall): array => ['name' => $toolCall->name, 'arguments' => $toolCall->arguments])
                ->all(),
            'sources' => $sources === null ? [] : $sources->sources,
            'unknown_sources' => $sources === null ? [] : $sources->unknown,
        ])->enrichWithMetaData($response, $maxSteps);
    }

    /**
     * The slugs of the sources, in the sequence of the answer.
     *
     * @return list<string>
     */
    public function sourceSlugs(): array
    {
        return array_map(fn (SourceData $source): string => $source->slug, $this->sources);
    }
}
