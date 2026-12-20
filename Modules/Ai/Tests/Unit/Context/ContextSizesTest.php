<?php

namespace Modules\Ai\Tests\Unit\Context;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\Request;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Context\SummaryMessage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContextSizesTest extends TestCase
{
    #[Test]
    public function it_measures_the_characters_of_each_part_of_a_step(): void
    {
        $sizes = ContextSizes::of($this->step(messages: [
            new UserMessage('How much did I pay?'),
            new AssistantMessage('I read your trips.', new Collection([new ToolCall('call-1', 'ListTrips', ['limit' => 20])])),
            new ToolResultMessage(new Collection([new ToolResult('call-1', 'ListTrips', ['limit' => 20], '{"data":[]}')])),
        ]));

        $this->assertSame(10, $sizes->instructions);
        $this->assertSame(19, $sizes->userMessages);
        $this->assertSame(18 + strlen('ListTrips') + strlen('{"limit":20}'), $sizes->assistantMessages);
        $this->assertSame(['ListTrips' => 11], $sizes->toolResults);
        $this->assertSame(0, $sizes->outputSchema);
    }

    #[Test]
    public function each_message_before_the_last_message_of_the_user_is_history(): void
    {
        $sizes = ContextSizes::of($this->step(messages: [
            new UserMessage('How much did I pay?'),
            new AssistantMessage('', new Collection([new ToolCall('call-1', 'ListTrips', ['limit' => 20])])),
            new ToolResultMessage(new Collection([new ToolResult('call-1', 'ListTrips', ['limit' => 20], str_repeat('a', 300))])),
            new AssistantMessage('You paid 1992.91 AED.'),
            new UserMessage('And in October?'),
            new AssistantMessage('', new Collection([new ToolCall('call-2', 'ListTrips', ['from' => '2026-10-01'])])),
            new ToolResultMessage(new Collection([new ToolResult('call-2', 'ListTrips', ['from' => '2026-10-01'], str_repeat('b', 120))])),
        ]));

        $this->assertSame(19 + strlen('ListTrips') + strlen('{"limit":20}') + 21, $sizes->historyMessages);
        $this->assertSame(300, $sizes->historyToolResults);
        $this->assertSame(15, $sizes->userMessages);
        $this->assertSame(strlen('ListTrips') + strlen('{"from":"2026-10-01"}'), $sizes->assistantMessages);
        $this->assertSame(['ListTrips' => 120], $sizes->toolResults);
        $this->assertSame($sizes->historyMessages + 300, $sizes->historyCharacters());
        $this->assertSame(420, $sizes->toolResultCharacters());
        $this->assertSame($sizes->total() - 420, $sizes->textCharacters());
    }

    #[Test]
    public function a_conversation_summary_is_its_own_part_of_the_history_and_starts_no_turn(): void
    {
        $sizes = ContextSizes::of($this->step(messages: [
            new SummaryMessage(str_repeat('s', 500)),
            new UserMessage('And in October?'),
        ]));

        $this->assertSame([500, 0, 15], [$sizes->conversationSummary, $sizes->historyMessages, $sizes->userMessages]);
        $this->assertSame(500, $sizes->historyCharacters());
        $this->assertSame(500, $sizes->parts()[ContextSizes::ConversationSummary]);
        $this->assertSame(500, ContextSizes::fromArray($sizes->toArray())->conversationSummary);
    }

    #[Test]
    public function a_run_with_one_message_of_the_user_has_no_history(): void
    {
        $sizes = ContextSizes::of($this->step(messages: [
            new UserMessage('How much did I pay?'),
            new ToolResultMessage(new Collection([new ToolResult('call-1', 'ListTrips', [], str_repeat('a', 300))])),
        ]));

        $this->assertSame(0, $sizes->historyCharacters());
        $this->assertSame(['ListTrips' => 300], $sizes->toolResults);
    }

    #[Test]
    public function the_parts_of_a_request_can_be_measured_before_a_step_exists(): void
    {
        $messages = [new UserMessage('How much did I pay?'), new AssistantMessage('You paid 1992.91 AED.'), new UserMessage('And in October?')];

        $this->assertEquals(
            ContextSizes::of($this->step(messages: $messages, tools: [$this->tool('Reads one trip.')])),
            ContextSizes::measure('Be useful.', [$this->tool('Reads one trip.')], $messages),
        );
    }

    #[Test]
    public function a_tool_definition_is_the_name_the_description_and_the_schema_of_the_arguments(): void
    {
        $sizes = ContextSizes::of($this->step(tools: [$this->tool('Reads one trip.')]));

        $schema = '{"type":"object","properties":{"trip_id":{"type":"integer","description":"The id of the trip."}},"required":["trip_id"],"additionalProperties":false}';

        $this->assertSame(mb_strlen('LookupTripTool') + mb_strlen('Reads one trip.') + mb_strlen($schema), $sizes->toolDefinitions);
    }

    #[Test]
    public function a_tool_search_is_measured_as_the_definitions_of_the_tools_that_it_wraps_and_names_them(): void
    {
        $lookup = $this->tool('Reads one trip.');
        $refunds = $this->tool('Reads the refunds of one trip.');
        $search = new ToolSearch([$lookup, $refunds]);

        $one = fn (Tool $tool): int => ContextSizes::of($this->step(tools: [$tool]))->toolDefinitions;

        $this->assertSame($one($lookup) + $one($lookup) + $one($refunds), ContextSizes::of($this->step(tools: [$lookup, $search]))->toolDefinitions);
        $this->assertSame('ToolSearch(LookupTripTool, LookupTripTool)', ContextSizes::toolName($search));
        $this->assertSame('LookupTripTool', ContextSizes::toolName($lookup));
    }

    #[Test]
    public function each_tool_result_counts_for_its_tool_and_two_results_of_one_tool_add_up(): void
    {
        $sizes = ContextSizes::of($this->step(messages: [
            new ToolResultMessage(new Collection([
                new ToolResult('call-1', 'ListTrips', [], str_repeat('a', 300)),
                new ToolResult('call-2', 'LookupPayments', [], str_repeat('b', 40)),
            ])),
            new ToolResultMessage(new Collection([new ToolResult('call-3', 'ListTrips', ['page' => 2], str_repeat('c', 200))])),
        ]));

        $this->assertSame(['ListTrips' => 500, 'LookupPayments' => 40], $sizes->toolResults);
        $this->assertSame(540, $sizes->parts()['tool results: ListTrips'] + $sizes->parts()['tool results: LookupPayments']);
    }

    #[Test]
    public function an_assistant_message_with_replay_blocks_counts_the_reasoning_the_text_and_the_tool_calls_and_not_the_signature(): void
    {
        $message = new AssistantMessage('', replayBlocks: [
            ['type' => 'thinking', 'thinking' => 'Omar has more trips.', 'signature' => str_repeat('s', 500)],
            ['type' => 'text', 'text' => 'Page 2 is full.'],
            ['type' => 'tool_use', 'id' => 'call-2', 'name' => 'ListTrips', 'input' => ['page' => 3]],
        ]);

        $sizes = ContextSizes::of($this->step(messages: [$message]));

        $this->assertSame(mb_strlen('Omar has more trips.') + mb_strlen('Page 2 is full.') + mb_strlen('ListTrips') + mb_strlen('{"page":3}'), $sizes->assistantMessages);
    }

    #[Test]
    public function the_output_schema_of_an_agent_with_structured_output_is_a_part(): void
    {
        $factory = new JsonSchemaTypeFactory;

        $sizes = ContextSizes::of($this->step(schema: ['category' => $factory->string()->required()]));

        $this->assertSame(mb_strlen('{"type":"object","properties":{"category":{"type":"string"}},"required":["category"],"additionalProperties":false}'), $sizes->outputSchema);
    }

    #[Test]
    public function a_character_of_arabic_counts_as_one_character_and_not_as_its_bytes(): void
    {
        $sizes = ContextSizes::of($this->step(messages: [new UserMessage('أين المبلغ؟')]));

        $this->assertSame(11, $sizes->userMessages);
    }

    #[Test]
    public function the_estimated_tokens_give_each_part_its_share_and_add_up_to_the_real_tokens(): void
    {
        $sizes = new ContextSizes(instructions: 9302, toolDefinitions: 2869, userMessages: 250, toolResults: ['ListTrips' => 15424, 'LookupPayments' => 3818]);

        $tokens = $sizes->estimatedTokens(14633);

        $this->assertSame(14633, array_sum($tokens));
        $this->assertSame([
            'instructions' => 4299,
            'tool definitions' => 1326,
            'output schema' => 0,
            'user messages' => 116,
            'assistant messages' => 0,
            'tool results: ListTrips' => 7128,
            'tool results: LookupPayments' => 1764,
            'history: messages' => 0,
            'history: tool results' => 0,
            'history: summary' => 0,
        ], $tokens);
    }

    #[Test]
    public function a_step_without_characters_gives_each_part_zero_tokens(): void
    {
        $this->assertSame([0], array_values(array_unique((new ContextSizes)->estimatedTokens(500))));
    }

    #[Test]
    public function the_array_of_a_row_gives_the_same_sizes(): void
    {
        $sizes = new ContextSizes(instructions: 9302, toolDefinitions: 2869, outputSchema: 12, userMessages: 250, assistantMessages: 68, toolResults: ['ListTrips' => 15424], historyMessages: 900, historyToolResults: 1100);

        $this->assertEquals($sizes, ContextSizes::fromArray($sizes->toArray()));
        $this->assertSame(29925, $sizes->total());
    }

    /**
     * @param  list<Message>  $messages
     * @param  list<Tool|ToolSearch>  $tools
     * @param  ?array<string, mixed>  $schema
     */
    private function step(array $messages = [], array $tools = [], ?array $schema = null): PendingStep
    {
        return new PendingStep(
            number: 0,
            isFinalStep: false,
            provider: 'anthropic',
            model: 'claude-sonnet-5-5',
            instructions: 'Be useful.',
            messages: $messages,
            tools: $tools,
            schema: $schema,
            options: null,
        );
    }

    private function tool(string $description): Tool
    {
        return new LookupTripTool($description);
    }
}

/**
 * A tool with one argument, for the size of a definition.
 */
final class LookupTripTool implements Tool
{
    public function __construct(private readonly string $description) {}

    public function description(): string
    {
        return $this->description;
    }

    public function schema(JsonSchema $schema): array
    {
        return ['trip_id' => $schema->integer()->description('The id of the trip.')->required()];
    }

    public function handle(Request $request): string
    {
        return '';
    }
}
