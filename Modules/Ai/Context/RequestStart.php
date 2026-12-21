<?php

namespace Modules\Ai\Context;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * The stable start of each request of an agent: the tool definitions and the instructions, as the AI provider gets
 * them, in the sequence of the request. This is the text that the prompt cache keeps (ADR 0025).
 *
 * The AI provider compares a request with the cache from its first character. One character that is different ends
 * the match there, and each token after it has the full input price. So this text must be the same for each user of
 * one channel and one task, on each day, in each request. StableRequestStartTest compares it for two users, on two
 * dates, and in two requests, and it looks for the data of a user in it.
 *
 * A tool definition is the name, the description, and the JSON schema of the arguments, as ContextSizes measures it.
 * A ToolSearch is its name and the names of the tools that it wraps: the AI provider loads their definitions when the
 * model searches, after the cached start.
 */
final readonly class RequestStart
{
    private function __construct(
        public string $toolDefinitions,
        public string $instructions,
    ) {}

    public static function of(Agent $agent): self
    {
        $tools = $agent instanceof HasTools ? [...$agent->tools()] : [];

        return new self(
            (string) json_encode(array_map(self::definition(...), $tools), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            (string) $agent->instructions(),
        );
    }

    /**
     * The whole start, in the sequence of the request: the tool definitions, then the instructions.
     */
    public function text(): string
    {
        return $this->toolDefinitions.PHP_EOL.$this->instructions;
    }

    /**
     * @return array<string, mixed>|string
     */
    private static function definition(object $tool): array|string
    {
        if ($tool instanceof ToolSearch) {
            return 'ToolSearch('.implode(', ', array_map(ToolNameResolver::resolve(...), $tool->tools)).')';
        }

        if (! $tool instanceof Tool) {
            return $tool::class;
        }

        $schema = $tool->schema(new JsonSchemaTypeFactory);

        return [
            'name' => ToolNameResolver::resolve($tool),
            'description' => (string) $tool->description(),
            'input_schema' => $schema === [] ? [] : (new ObjectSchema($schema))->toSchema(),
        ];
    }
}
