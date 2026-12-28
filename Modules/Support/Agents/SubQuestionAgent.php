<?php

namespace Modules\Support\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\ValidationRules;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Modules\Ai\Middleware\InspectContext;
use Modules\Support\Agents\Concerns\ReadsInstructionsFile;

/**
 * Divides a message into its sub-questions (ADR 0053): one complete question in English for each subject of the message.
 * Code searches the help articles one time for each of them (DivideQuestion). The agent answers nothing, it has no tool,
 * and it reads no data of Oktopus.
 *
 * MaxTokens: three questions of 25 words have approximately 120 tokens. A result that the limit cut is not valid, and code
 * searches with the complete message.
 *
 * Thinking is off, as in SearchQuestionAgent: its tokens count in MaxTokens, and the user waits for them.
 *
 * Timeout: the user waits for this request before the first text of the answer. After 5 seconds, one search with the
 * complete message is better than a longer wait.
 */
#[MaxTokens(300)]
#[Timeout(5)]
class SubQuestionAgent implements Agent, HasMiddleware, HasProviderOptions, HasStructuredOutput
{
    use Promptable,
        ReadsInstructionsFile;

    public const string InstructionsPath = 'resources/prompts/sub-question-agent.md';

    /** The most characters of one question: the maximum of a search (`support.articles.search.max_question_length`). */
    public const int MaxQuestionLength = 300;

    /** The most questions of one message. Rule 7 of the instructions has the same number. Each question is one search. */
    public const int MaxQuestions = 3;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'questions' => $schema->array()
                ->items($schema->string()->max(self::MaxQuestionLength)->required())
                ->min(1)
                ->max(self::MaxQuestions)
                ->description('One complete question in English for each subject of the message, in the sequence of the message. One question when the message has one subject.')
                ->required(),
        ];
    }

    /**
     * The rules that a result must pass before code searches with it, built from schema().
     *
     * @return array<string, array<int, mixed>>
     */
    public function validationRules(): array
    {
        $factory = new JsonSchemaTypeFactory;

        return ValidationRules::for($factory->object($this->schema($factory)));
    }

    /**
     * The options for the AI provider: with Anthropic, no thinking. The other AI providers get no options.
     *
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $provider === Lab::Anthropic ? ['thinking' => ['type' => 'disabled']] : [];
    }

    /**
     * The context inspector records the step.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new InspectContext(self::class)];
    }
}
