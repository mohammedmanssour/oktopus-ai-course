<?php

namespace Modules\Ai\Context;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Providers\Tools\ProviderTool;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * The characters of each part of the context of one step, as the AI provider gets it:
 *
 * - the instructions;
 * - the tool definitions: the name, the description, and the JSON schema of the arguments of each tool;
 * - the output schema of an agent with structured output;
 * - the user messages: the prompt of the current turn;
 * - the assistant messages: the earlier reasoning and text of the model in the current turn, and the name and the
 *   arguments of each tool call;
 * - the tool results of the current turn, for each tool by its name;
 * - the history: the messages and the tool results of the earlier turns of a conversation;
 * - the conversation summary: the block that replaces the old turns of a conversation (CompactConversation).
 *
 * The current turn starts at the last message of the user. Each message before it is history: a run sends it
 * again, and nothing in the current turn made it. A run with no conversation has no history.
 *
 * The AI provider counts one number of input tokens for a step, and it does not divide it by part. So the
 * inspector stores characters, and a report gives each part its share of the real tokens (estimatedTokens()).
 * A character is a character of the text (mb_strlen), not a byte: an Arabic text has two bytes for most letters.
 *
 * The object holds numbers and tool names only, never the text of a part.
 */
final readonly class ContextSizes
{
    public const string Instructions = 'instructions';

    public const string ToolDefinitions = 'tool definitions';

    public const string OutputSchema = 'output schema';

    public const string UserMessages = 'user messages';

    public const string AssistantMessages = 'assistant messages';

    /** The prefix of the part of the results of one tool: `tool results: ListTrips`. */
    public const string ToolResultsPrefix = 'tool results: ';

    public const string HistoryMessages = 'history: messages';

    public const string HistoryToolResults = 'history: tool results';

    public const string ConversationSummary = 'history: summary';

    /**
     * @param  array<string, int>  $toolResults  the characters of the results of each tool, by the name of the tool
     * @param  int  $historyMessages  the characters of the user messages and the assistant messages of the earlier turns
     * @param  int  $historyToolResults  the characters of the tool results of the earlier turns
     * @param  int  $conversationSummary  the characters of the summary that replaces the old turns
     */
    public function __construct(
        public int $instructions = 0,
        public int $toolDefinitions = 0,
        public int $outputSchema = 0,
        public int $userMessages = 0,
        public int $assistantMessages = 0,
        public array $toolResults = [],
        public int $historyMessages = 0,
        public int $historyToolResults = 0,
        public int $conversationSummary = 0,
    ) {}

    /**
     * The name of a tool in a row of the inspector. A ToolSearch names the tools that it wraps:
     * `ToolSearch(LookupRefunds, ListSupportRequests)`.
     */
    public static function toolName(Tool|ProviderTool $tool): string
    {
        return $tool instanceof ToolSearch
            ? 'ToolSearch('.implode(', ', array_map(ToolNameResolver::resolve(...), $tool->tools)).')'
            : ToolNameResolver::resolve($tool);
    }

    /**
     * Measures the step as the middleware gets it. The inspector is the last middleware, so the step is the
     * step that the AI provider gets: with the paragraph of AnswerOnTheLastStep on the last step.
     */
    public static function of(PendingStep $step): self
    {
        return self::measure($step->instructions, $step->tools, $step->messages, $step->schema);
    }

    /**
     * Measures the parts of a request before a step exists: the check of the context limit uses it before the
     * stream of a turn starts.
     *
     * @param  array<int, Tool|ProviderTool>  $tools
     * @param  array<int, Message>  $messages  the history, the prompt, and the messages of the current run
     * @param  array<string, mixed>|null  $schema
     */
    public static function measure(?string $instructions, array $tools, array $messages, ?array $schema = null): self
    {
        $messages = array_values($messages);
        $turnStart = self::turnStart($messages);
        $userMessages = 0;
        $assistantMessages = 0;
        $toolResults = [];
        $historyMessages = 0;
        $historyToolResults = 0;
        $conversationSummary = 0;

        foreach ($messages as $index => $message) {
            $isHistory = $index < $turnStart;

            if ($message instanceof SummaryMessage) {
                $conversationSummary += mb_strlen((string) $message->content);
            } elseif ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    /** @var ToolResult $result */
                    if ($isHistory) {
                        $historyToolResults += mb_strlen($result->text());
                    } else {
                        $toolResults[$result->name] = ($toolResults[$result->name] ?? 0) + mb_strlen($result->text());
                    }
                }
            } elseif ($message instanceof AssistantMessage) {
                $isHistory ? $historyMessages += self::assistantMessage($message) : $assistantMessages += self::assistantMessage($message);
            } elseif ($message->role === MessageRole::User) {
                $isHistory ? $historyMessages += mb_strlen((string) $message->content) : $userMessages += mb_strlen((string) $message->content);
            }
        }

        return new self(
            instructions: mb_strlen((string) $instructions),
            toolDefinitions: array_sum(array_map(self::toolDefinition(...), $tools)),
            outputSchema: blank($schema) ? 0 : mb_strlen(self::json((new ObjectSchema($schema))->toSchema())),
            userMessages: $userMessages,
            assistantMessages: $assistantMessages,
            toolResults: $toolResults,
            historyMessages: $historyMessages,
            historyToolResults: $historyToolResults,
            conversationSummary: $conversationSummary,
        );
    }

    /**
     * @param  array<string, mixed>  $sizes  the `sizes` column of a row
     */
    public static function fromArray(array $sizes): self
    {
        return new self(
            instructions: (int) ($sizes['instructions'] ?? 0),
            toolDefinitions: (int) ($sizes['tool_definitions'] ?? 0),
            outputSchema: (int) ($sizes['output_schema'] ?? 0),
            userMessages: (int) ($sizes['user_messages'] ?? 0),
            assistantMessages: (int) ($sizes['assistant_messages'] ?? 0),
            toolResults: array_map(intval(...), (array) ($sizes['tool_results'] ?? [])),
            historyMessages: (int) ($sizes['history_messages'] ?? 0),
            historyToolResults: (int) ($sizes['history_tool_results'] ?? 0),
            conversationSummary: (int) ($sizes['conversation_summary'] ?? 0),
        );
    }

    /**
     * @return array{instructions: int, tool_definitions: int, output_schema: int, user_messages: int, assistant_messages: int, tool_results: array<string, int>, history_messages: int, history_tool_results: int, conversation_summary: int}
     */
    public function toArray(): array
    {
        return [
            'instructions' => $this->instructions,
            'tool_definitions' => $this->toolDefinitions,
            'output_schema' => $this->outputSchema,
            'user_messages' => $this->userMessages,
            'assistant_messages' => $this->assistantMessages,
            'tool_results' => $this->toolResults,
            'history_messages' => $this->historyMessages,
            'history_tool_results' => $this->historyToolResults,
            'conversation_summary' => $this->conversationSummary,
        ];
    }

    /**
     * The characters of each part, by the name that a report prints. The results of each tool are one part.
     *
     * @return array<string, int>
     */
    public function parts(): array
    {
        $parts = [
            self::Instructions => $this->instructions,
            self::ToolDefinitions => $this->toolDefinitions,
            self::OutputSchema => $this->outputSchema,
            self::UserMessages => $this->userMessages,
            self::AssistantMessages => $this->assistantMessages,
        ];

        foreach ($this->toolResults as $tool => $characters) {
            $parts[self::ToolResultsPrefix.$tool] = $characters;
        }

        $parts[self::HistoryMessages] = $this->historyMessages;
        $parts[self::HistoryToolResults] = $this->historyToolResults;
        $parts[self::ConversationSummary] = $this->conversationSummary;

        return $parts;
    }

    public function total(): int
    {
        return array_sum($this->parts());
    }

    /**
     * The characters of the text parts: each part that is not a tool result.
     */
    public function textCharacters(): int
    {
        return $this->instructions + $this->toolDefinitions + $this->outputSchema + $this->userMessages
            + $this->assistantMessages + $this->historyMessages + $this->conversationSummary;
    }

    /**
     * The characters of the tool results, of the current turn and of the history.
     */
    public function toolResultCharacters(): int
    {
        return array_sum($this->toolResults) + $this->historyToolResults;
    }

    /**
     * The characters of the history: the messages and the tool results of the earlier turns, and the summary that
     * replaces the old turns.
     */
    public function historyCharacters(): int
    {
        return $this->historyMessages + $this->historyToolResults + $this->conversationSummary;
    }

    /**
     * The share of each part in the real input tokens of the step, in proportion to its characters. It is an
     * estimate: the AI provider counts one number for the step, a token is not a fixed count of characters, and the
     * AI provider adds tokens of its own for the tool use. Use it to find the largest part, not to bill a user.
     *
     * @return array<string, int>
     */
    public function estimatedTokens(int $inputTokens): array
    {
        $parts = $this->parts();
        $total = $this->total();

        if ($total === 0) {
            return array_map(fn (): int => 0, $parts);
        }

        // Each part gets the whole tokens of its share, and the tokens that are left go to the largest remainders.
        // So the parts of a step add up to the real input tokens of the step.
        $exact = array_map(fn (int $characters): float => $inputTokens * $characters / $total, $parts);
        $tokens = array_map(fn (float $share): int => (int) floor($share), $exact);
        $remainders = array_map(fn (float $share, int $whole): float => $share - $whole, $exact, $tokens);
        $remainders = array_combine(array_keys($parts), $remainders);

        arsort($remainders);

        foreach (array_slice(array_keys($remainders), 0, $inputTokens - array_sum($tokens)) as $part) {
            $tokens[$part]++;
        }

        return $tokens;
    }

    /**
     * The index of the message that starts the current turn: the last message that starts a turn (Turns). Each
     * message before it is history.
     *
     * @param  list<Message>  $messages
     */
    private static function turnStart(array $messages): int
    {
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            if (Turns::starts($messages[$index])) {
                return $index;
            }
        }

        return 0;
    }

    /**
     * The characters of one assistant message, as the AI provider gets it again in the next step. With replay
     * blocks, the gateway sends the blocks of the AI provider as they came: the reasoning of the model, its text,
     * and its tool calls. So the reasoning is a part of the input of each later step of the run. The signature of
     * a reasoning block is not text of the model, and it is not counted.
     */
    private static function assistantMessage(AssistantMessage $message): int
    {
        if ($message->replayBlocks === []) {
            return mb_strlen((string) $message->content) + $message->toolCalls->sum(
                fn (ToolCall $call): int => mb_strlen($call->name) + mb_strlen(self::json($call->arguments)),
            );
        }

        $characters = 0;

        foreach ($message->replayBlocks as $block) {
            if (! is_array($block)) {
                continue;
            }

            foreach (['text', 'thinking', 'name'] as $key) {
                $characters += is_string($block[$key] ?? null) ? mb_strlen($block[$key]) : 0;
            }

            $characters += isset($block['input']) ? mb_strlen(self::json($block['input'])) : 0;
        }

        return $characters;
    }

    /**
     * The characters of one tool definition, as the AI provider gets it: the name, the description, and the JSON
     * schema of the arguments. A provider tool, such as a web search, has no definition in the request.
     *
     * A ToolSearch is measured as the definitions of the tools that it wraps. The model does not read those
     * definitions until it searches, but the AI provider adds a search tool of its own, with no text in the request.
     * In Oktopus, a real count of the two gave 385 tokens for the search tool and 325 for the two definitions that
     * it wrapped, so the estimate stays near the real size, a little low.
     */
    private static function toolDefinition(object $tool): int
    {
        if ($tool instanceof ToolSearch) {
            return array_sum(array_map(self::toolDefinition(...), $tool->tools));
        }

        if (! $tool instanceof Tool) {
            return 0;
        }

        $schema = $tool->schema(new JsonSchemaTypeFactory);

        return mb_strlen(ToolNameResolver::resolve($tool)) + mb_strlen((string) $tool->description())
            + mb_strlen(self::json($schema === [] ? [] : (new ObjectSchema($schema))->toSchema()));
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
