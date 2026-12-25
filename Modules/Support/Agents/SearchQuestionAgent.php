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
 * Writes the search question of a message (ADR 0045): one complete question in English, with the subject that the last
 * turns give. Code searches the help articles with it (WriteSearchQuestion). The agent answers nothing, it has no tool,
 * and it reads no data of Oktopus.
 *
 * It also says if the message needs a help article. "Thank you." with the subject of the last turn is near to many
 * articles, so without this field each such message gets a block that nobody needs.
 *
 * MaxTokens: a question of 300 characters in English has approximately 75 tokens, and the two keys are short. A result
 * that the limit cut is not valid, and code searches with the words of the user.
 *
 * Thinking is off (providerOptions()). claude-haiku-5-5 thinks by default when it decides that a message needs it, and the
 * tokens of its thinking count in MaxTokens. Measured on 2026-12-25: a message in Arabic used 198 of the 200 tokens to
 * think, and the result was cut after two characters. A larger limit makes the user wait longer for a small rewrite.
 *
 * Timeout: the user waits for this request before the first text of the answer. The 12 requests of
 * the eval group `follow_up` took 0.8 to 1.0 seconds. After 5 seconds, a search with the words of the user is better than a longer wait.
 *
 * The instructions have no cache marker: they are below the minimum size of an entry of the prompt cache.
 */
#[MaxTokens(200)]
#[Timeout(5)]
class SearchQuestionAgent implements Agent, HasMiddleware, HasProviderOptions, HasStructuredOutput
{
    use Promptable,
        ReadsInstructionsFile;

    public const string InstructionsPath = 'resources/prompts/search-question-agent.md';

    /** The most characters of the question: the maximum of a search (`support.articles.search.max_question_length`). */
    public const int MaxQuestionLength = 300;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()
                ->max(self::MaxQuestionLength)
                ->description('The newest message as one complete question in English, which a reader understands without the conversation.')
                ->required(),
            'needs_help_articles' => $schema->boolean()
                ->description('False only when no help article can help: thanks, a greeting, or a question for a value of one trip or one payment.')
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
