<?php

namespace Modules\Support\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\ValidationRules;
use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Modules\Ai\Middleware\InspectContext;
use Modules\Support\Agents\Concerns\ReadsInstructionsFile;
use Modules\Support\Enums\AmountLabel;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;

/**
 * Writes the triage of one support request, for the admin who decides which one to read first. It has its
 * instructions and the support request, and no data of Oktopus: it knows no trip and no payment.
 *
 * The answer is an array that obeys schema(), not text. The AI provider guarantees the keys and the enum values.
 * It does not guarantee the limits: the SDK removes `max()`, `min()` and `pattern()` from the schema that
 * Anthropic gets and writes them in the description of the field. validationRules() checks each limit again,
 * from the same schema. Nothing guarantees that a value is correct.
 *
 * MaxTokens is the most the model may write in one answer, and the reasoning tokens count in it. On the 24
 * support requests of the demo data, a triage had 146 tokens at most, and the model added up to 637 reasoning
 * tokens to a hard one: 769 in the largest answer. The limit is about two times that. An answer that reaches
 * the limit is cut, and a cut answer is no triage.
 * Timeout is the seconds the app waits for the AI provider: it must stay below the time limit of a request
 * (`max_execution_time` in config/octane.php).
 *
 * The context inspector records its one step. The agent has no tools, so the row shows the cost of the
 * instructions, the output schema, and the support request.
 *
 * The prompt cache (ADR 0025): the instructions and the output schema are the same in each request, and they are
 * above the minimum of 512 tokens. A triage reads the cache only when another triage came in the 5 minutes before
 * it; a triage alone pays 1.25 times the input price for the write, approximately $0.001 more. The lesson did not
 * measure the traffic of support requests: read the cache rate of this agent with ai:context:runs.
 */
#[CacheInstructions]
#[MaxTokens(1500)]
#[Timeout(20)]
class SupportRequestTriageAgent implements Agent, HasMiddleware, HasStructuredOutput
{
    use Promptable,
        ReadsInstructionsFile;

    public const string InstructionsPath = 'resources/prompts/support-request-triage-agent.md';

    /** The most characters the summary may have. */
    public const int MaxSummaryLength = 200;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()
                ->enum(SupportRequestCategory::class)
                ->description('The one category of the problem that the writer wants solved.')
                ->required(),
            'priority' => $schema->string()
                ->enum(SupportRequestPriority::class)
                ->description('How soon an admin must read the support request.')
                ->required(),
            'language' => $schema->string()
                ->pattern('^[a-z]{2}$')
                ->description('The language that the writer uses most, as an ISO 639-1 code of two lower-case letters: "en" or "ar".')
                ->required(),
            'summary' => $schema->string()
                ->max(self::MaxSummaryLength)
                ->description('One sentence in English for an admin: what occurred and what the writer asks for.')
                ->required(),
            'is_safety_report' => $schema->boolean()
                ->description('True when the support request reports danger, an injury, a threat, violence, or dangerous driving.')
                ->required(),
            'amounts' => $schema->array()
                ->items($schema->object([
                    'value' => $schema->integer()
                        ->min(1)
                        ->description('The amount in the minor unit of the currency, as a whole number: 90.40 AED is 9040, and 113 AED is 11300.')
                        ->required(),
                    'currency' => $schema->string()
                        ->pattern('^[A-Z]{3}$')
                        ->nullable()
                        ->description('The ISO 4217 code of the currency that the writer names: "AED" for AED, dirhams, or درهم. Null when the writer names no currency.')
                        ->required(),
                    'label' => $schema->string()
                        ->enum(AmountLabel::class)
                        ->description('What the writer says the amount is. Use "other" when the writer does not say.')
                        ->required(),
                ]))
                ->description('Each amount of money that the writer states, in the order of the text. Empty when the writer states none.')
                ->required(),
        ];
    }

    /**
     * The rules that an answer must pass before the app uses it, built from schema(). A limit of the schema is
     * a rule here also, so the schema and the rules cannot disagree.
     *
     * @return array<string, array<int, mixed>>
     */
    public function validationRules(): array
    {
        $factory = new JsonSchemaTypeFactory;

        return [
            ...ValidationRules::for($factory->object($this->schema($factory))),

            // In the schema, "required" means that the key is present. In Laravel, "required" also refuses an
            // empty array, and most support requests state no amount.
            'amounts' => ['present', 'list'],
        ];
    }

    /**
     * The first eight characters of the hash of the instructions and of the output schema. The model reads the
     * name, the description and the limits of each field, so a change of the schema is a change of the prompt.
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
