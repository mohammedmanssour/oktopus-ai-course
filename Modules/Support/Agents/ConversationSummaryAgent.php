<?php

namespace Modules\Support\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\ValidationRules;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Modules\Ai\Middleware\InspectContext;
use Modules\Support\Agents\Concerns\ReadsInstructionsFile;

/**
 * Writes the summary of the old turns of a conversation (ADR 0023). SupportAgent reads the summary in place of those
 * turns. It has its instructions, the summary before it, and the turns, and no tool: it reads no data of Oktopus.
 *
 * The answer has a form, not a free paragraph. A free paragraph keeps the subject and loses the exact values. A list
 * of facts, each with its turn and its values, gives each value a place. The wishes of the user and the open
 * questions have their own lists, because a later answer must obey them. CheckConversationSummary then refuses a
 * summary with a value that is not in the turns.
 *
 * The model writes the facts and the wishes of the new turns only. SummarizeConversation adds them to the stored
 * ones: a model that rewrites the record of the earlier turns drops items of it, and nothing in the code knows.
 *
 * The AI provider guarantees the keys. It does not guarantee the limits: validationRules() checks them again, from
 * the same schema, as for the triage.
 *
 * MaxTokens: on four runs of the script omar-long, a summary had 1,566 output tokens at most. The limit is about two
 * times that. A cut summary fails the rules, and the conversation continues without it. Timeout is below the time
 * limit of a request, as for each agent of Oktopus: the slowest summary of the four runs took 6.6 seconds.
 */
#[MaxTokens(3000)]
#[Timeout(20)]
class ConversationSummaryAgent implements Agent, HasMiddleware, HasStructuredOutput
{
    use Promptable,
        ReadsInstructionsFile;

    public const string InstructionsPath = 'resources/prompts/conversation-summary-agent.md';

    /** The most characters of the text of the summary. */
    public const int MaxTextLength = 600;

    /** The most characters of one item of a list: one fact in one sentence. */
    public const int MaxItemLength = 400;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'facts' => $schema->array()
                ->items($schema->string()->max(self::MaxItemLength))
                ->description('Each fact of the new turns that a later question can need, the oldest first. Each one is one sentence that starts with "Turn N: " and has its exact values.')
                ->required(),
            'wishes' => $schema->array()
                ->items($schema->string()->max(self::MaxItemLength))
                ->description('Each new wish of the user for the rest of the conversation, such as a language or a format. Empty when there is none.')
                ->required(),
            'open_questions' => $schema->array()
                ->items($schema->string()->max(self::MaxItemLength))
                ->description('Each question of the user that the assistant did not answer. Empty when there is none.')
                ->required(),
            'text' => $schema->string()
                ->max(self::MaxTextLength)
                ->description('The subject of the whole conversation, in two or three sentences.')
                ->required(),
        ];
    }

    /**
     * The rules that a summary must pass before Oktopus stores it, built from schema().
     *
     * @return array<string, array<int, mixed>>
     */
    public function validationRules(): array
    {
        $factory = new JsonSchemaTypeFactory;

        return [
            ...ValidationRules::for($factory->object($this->schema($factory))),

            // In Laravel, "required" also refuses an empty array, and most conversations have no wish.
            'facts' => ['present', 'list'],
            'wishes' => ['present', 'list'],
            'open_questions' => ['present', 'list'],
        ];
    }

    /**
     * The first eight characters of the hash of the instructions and of the output schema.
     */
    public function instructionsVersion(): string
    {
        $factory = new JsonSchemaTypeFactory;

        return substr(hash('sha256', $this->instructions().json_encode($factory->object($this->schema($factory))->toArray())), 0, 8);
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
