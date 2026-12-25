<?php

namespace Modules\Support\Data;

use Laravel\Ai\Responses\AgentResponse as SdkAgentResponse;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Support\HelpArticles\AnswerSources;
use Modules\Support\HelpArticles\TurnArticles;
use Modules\Users\Enums\Channel;
use MohammedManssour\DTO\Support\MapInto;

/**
 * The answer of the model to one question, with the tool calls it made to write it.
 */
class AnswerData extends AgentResponse
{
    /** The text of the answer. For a direct answer, the text has no marker: `sources` and `no_answer` have them. */
    public string $text;

    /**
     * The tool calls of the model, in the order it made them. The eval scores the tool and the arguments.
     *
     * @var list<ToolCallData>
     */
    #[MapInto(ToolCallData::class)]
    public array $tool_calls = [];

    /**
     * The sources that the app shows: the help articles that the answer names, that its reader can open, and that the
     * turn retrieved (AnswerSources, ADR 0035 and ADR 0041). A refusal has none.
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
     * The slugs of articles that the reader can open and that the turn did not retrieve. They are never shown.
     *
     * @var list<string>
     */
    public array $unretrieved_sources = [];

    /**
     * Each slug that a source line of the answer names, also the ones that are not shown. An eval reads it.
     *
     * @var list<string>
     */
    public array $named_sources = [];

    /**
     * True when the answer is a refusal: the model wrote the marker `[NO_ANSWER]`, because no help article of the turn
     * answers the question (ADR 0041). The app then shows the way to a support request.
     */
    public bool $no_answer = false;

    /**
     * The step limit of the agent marks an answer at that limit as not complete.
     *
     * With the channel of the reader of a direct answer, the markers of the text become `sources` and `no_answer`: a
     * direct answer goes to a rider or a driver, who never reads a marker. The turn has the help articles of the
     * prompt of this answer: a source is shown only when the turn retrieved it, so without a turn no source is shown.
     * Without a reader, the text keeps its markers: an admin reads a draft answer with them, and removes them before
     * the answer is sent.
     */
    public static function fromAgentResponse(SdkAgentResponse $response, ?int $maxSteps = null, ?Channel $reader = null, ?TurnArticles $turn = null): static
    {
        $sources = $reader === null ? null : AnswerSources::read($response->text, $reader, $turn ?? TurnArticles::none());

        return static::fromArray([
            'text' => $sources === null ? $response->text : $sources->text,
            'tool_calls' => $response->toolCalls
                ->map(fn (ToolCall $toolCall): array => ['name' => $toolCall->name, 'arguments' => $toolCall->arguments])
                ->all(),
            'sources' => $sources === null ? [] : $sources->sources,
            'unknown_sources' => $sources === null ? [] : $sources->unknown,
            'unretrieved_sources' => $sources === null ? [] : $sources->unretrieved,
            'named_sources' => $sources === null ? [] : $sources->named,
            'no_answer' => $sources !== null && $sources->noAnswer,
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
