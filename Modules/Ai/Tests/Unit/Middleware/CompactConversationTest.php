<?php

namespace Modules\Ai\Tests\Unit\Middleware;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Modules\Ai\Context\CompactedSteps;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Context\SummaryMessage;
use Modules\Ai\Context\Turns;
use Modules\Ai\Middleware\CompactConversation;
use Modules\Ai\Middleware\InspectContext;
use Modules\Ai\Models\ContextStep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CompactConversationTest extends TestCase
{
    use RefreshDatabase;

    private const string InvocationId = '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10';

    private const string Summary = "<conversation_summary>\nTurn 1: trip 150 had a final fare of 112.60 AED.\n</conversation_summary>";

    #[Test]
    public function a_history_with_no_old_turn_passes_unchanged(): void
    {
        $pending = $this->step($this->conversation(turns: 3));

        $this->assertSame($pending, $this->passedOn($pending, new CompactConversation(keepTurns: 3)));
        $this->assertSame(0, app(CompactedSteps::class)->removedCharacters(self::InvocationId, 1));
    }

    #[Test]
    public function an_old_tool_result_gets_the_one_line_and_its_tool_call_stays(): void
    {
        $messages = $this->conversation(turns: 4);

        $compacted = (new CompactConversation(keepTurns: 2))->compact($messages);
        $turns = Turns::of($compacted);

        $this->assertCount(5, $turns);
        $this->assertSame(CompactConversation::RemovedResult, $this->results($turns[0])[0]->result);
        $this->assertSame(CompactConversation::RemovedResult, $this->results($turns[1])[0]->result);
        $this->assertSame('call-1', $this->results($turns[0])[0]->id);
        $this->assertInstanceOf(AssistantMessage::class, $turns[0][1]);
        $this->assertSame('LookupTrip', $turns[0][1]->toolCalls->first()->name);
        $this->assertSame(['trip_id' => 101], $turns[0][1]->toolCalls->first()->arguments);
        $this->assertSame('Trip 103: final fare 30.00 AED.', $this->results($turns[2])[0]->result);
    }

    #[Test]
    public function the_kept_turns_and_the_current_turn_are_unchanged(): void
    {
        $messages = $this->conversation(turns: 6);

        $compacted = (new CompactConversation(keepTurns: 2, summary: self::Summary, summaryThroughTurn: 2))->compact($messages);

        // Turns 5 and 6 of the history are kept, and turn 7 of the current question is its own turn: the last nine messages.
        $this->assertSame(array_slice($messages, -9), array_slice($compacted, -9));
    }

    #[Test]
    public function with_a_summary_the_summarized_turns_are_gone_and_the_summary_is_first(): void
    {
        $messages = $this->conversation(turns: 6);

        $compacted = (new CompactConversation(keepTurns: 2, summary: self::Summary, summaryThroughTurn: 3))->compact($messages);

        $this->assertInstanceOf(SummaryMessage::class, $compacted[0]);
        $this->assertSame(self::Summary, $compacted[0]->content);
        $this->assertSame('What was the fare of trip 104?', $compacted[1]->content);
        $this->assertInstanceOf(ToolResultMessage::class, $compacted[3]);
        $this->assertSame(CompactConversation::RemovedResult, $compacted[3]->toolResults->first()->result);
        $this->assertCount(4, Turns::of($compacted));
    }

    #[Test]
    public function a_history_that_starts_after_the_summary_keeps_each_turn_and_has_the_summary_first(): void
    {
        // A stored conversation is read from turn 4: the summary covers the turns 1 to 3, and they are not read.
        $messages = $this->conversation(turns: 8, firstTurn: 4);

        $compacted = (new CompactConversation(keepTurns: 2, summary: self::Summary, summaryThroughTurn: 3, firstTurn: 4))->compact($messages);
        $turns = Turns::of($compacted);

        $this->assertInstanceOf(SummaryMessage::class, $compacted[0]);
        $this->assertSame('What was the fare of trip 104?', $compacted[1]->content);
        $this->assertCount(6, $turns, 'The turns 4 to 8 of the history and the current turn.');
        $this->assertSame(CompactConversation::RemovedResult, $this->results($turns[2])[0]->result, 'Turn 6 is old: its result has the one line.');
        $this->assertSame('Trip 107: final fare 70.00 AED.', $this->results($turns[3])[0]->result, 'Turn 7 is a kept turn.');
    }

    #[Test]
    public function the_same_history_counted_from_turn_1_loses_turns_that_the_summary_does_not_cover(): void
    {
        // The defect that $firstTurn prevents: the turns 4 to 6 are counted as the turns 1 to 3 of the summary.
        $messages = $this->conversation(turns: 8, firstTurn: 4);

        $compacted = (new CompactConversation(keepTurns: 2, summary: self::Summary, summaryThroughTurn: 3))->compact($messages);

        $this->assertSame('What was the fare of trip 107?', $compacted[1]->content);
    }

    #[Test]
    public function a_summary_never_removes_a_kept_turn(): void
    {
        $messages = $this->conversation(turns: 4);

        $compacted = (new CompactConversation(keepTurns: 3, summary: self::Summary, summaryThroughTurn: 4))->compact($messages);

        $this->assertSame('What was the fare of trip 102?', $compacted[1]->content);
        $this->assertCount(4, Turns::of($compacted));
    }

    #[Test]
    public function each_step_of_one_turn_gets_the_same_start(): void
    {
        $middleware = new CompactConversation(keepTurns: 2, summary: self::Summary, summaryThroughTurn: 2);
        $history = $this->conversation(turns: 6);
        $firstStep = $middleware->compact($history);
        $secondStep = $middleware->compact([
            ...$history,
            new AssistantMessage('', new Collection([new ToolCall('call-7', 'LookupTrip', ['trip_id' => 107])])),
            new ToolResultMessage(new Collection([new ToolResult('call-7', 'LookupTrip', ['trip_id' => 107], 'Trip 107.')])),
        ]);

        $this->assertEquals($firstStep, array_slice($secondStep, 0, count($firstStep)));
    }

    #[Test]
    public function each_tool_call_keeps_its_result(): void
    {
        $compacted = (new CompactConversation(keepTurns: 1, summary: self::Summary, summaryThroughTurn: 2))->compact($this->conversation(turns: 6));

        $calls = [];
        $results = [];

        foreach ($compacted as $message) {
            if ($message instanceof AssistantMessage) {
                array_push($calls, ...$message->toolCalls->map(fn (ToolCall $call): string => $call->id)->all());
            }

            if ($message instanceof ToolResultMessage) {
                array_push($results, ...$message->toolResults->map(fn (ToolResult $result): string => $result->id)->all());
            }
        }

        $this->assertSame(['call-3', 'call-4', 'call-5', 'call-6'], $calls);
        $this->assertSame($calls, $results);
    }

    #[Test]
    public function the_step_gets_the_compacted_messages_and_the_inspector_records_what_was_removed(): void
    {
        config(['inspector.enabled' => true]);
        $messages = $this->conversation(turns: 6);
        $middleware = new CompactConversation(keepTurns: 2, summary: self::Summary, summaryThroughTurn: 2);
        $response = new StepResponse('Trip 107 cost 25.00 AED.', [], FinishReason::Stop, new TextUsage(3100, 40), new Meta('anthropic', 'claude-sonnet-5-5'));
        $inspector = new InspectContext('Modules\Support\Agents\SupportAgent');

        $passed = $this->passedOn($this->step($messages), $middleware);
        $middleware->handle($this->step($messages), fn (PendingStep $step): StepResult => $inspector->handle($step, fn (): StepResult => new StepResult($response)))->response();

        // The removed characters are the history that the step did not send. The summary has its own column.
        $removed = ContextSizes::measure(null, [], $messages)->total() - (ContextSizes::measure(null, [], $passed->messages)->total() - mb_strlen(self::Summary));
        $this->assertEquals($middleware->compact($messages), $passed->messages);
        $this->assertGreaterThan(0, $removed);

        $row = ContextStep::query()->sole();
        $this->assertSame($removed, $row->removed_characters);
        $this->assertSame(2, $row->summary_through_turn);
        $this->assertSame(mb_strlen(self::Summary), $row->contextSizes()->conversationSummary);
    }

    /**
     * The step that the middleware gives to the next layer.
     */
    #[Test]
    public function the_prompt_of_each_earlier_turn_passes_through_the_function_and_the_prompt_of_the_current_turn_stays(): void
    {
        $messages = [
            new UserMessage("<documents>\nA long text.\n</documents>\nQuestion 1"),
            new AssistantMessage('Answer 1'),
            new Message('user', "<documents>\nA second long text.\n</documents>\nQuestion 2"),
            new AssistantMessage('Answer 2'),
            new UserMessage("<documents>\nThe current text.\n</documents>\nQuestion 3"),
        ];
        $earlierPrompt = fn (string $prompt): string => (string) preg_replace('/<documents>.*<\/documents>/s', 'Documents: removed.', $prompt);

        $compacted = (new CompactConversation(keepTurns: 3, earlierPrompt: $earlierPrompt))->compact($messages);

        $this->assertSame(
            ["Documents: removed.\nQuestion 1", 'Answer 1', "Documents: removed.\nQuestion 2", 'Answer 2', "<documents>\nThe current text.\n</documents>\nQuestion 3"],
            array_map(fn (Message $message): string => (string) $message->content, $compacted),
        );
        $this->assertSame($messages[4], $compacted[4]);
        // The SDK reads a stored prompt as a Message: the class of each message stays.
        $this->assertSame([UserMessage::class, Message::class], [$compacted[0]::class, $compacted[2]::class]);
        $this->assertSame($compacted, (new CompactConversation(keepTurns: 3, earlierPrompt: $earlierPrompt))->compact($compacted));
    }

    #[Test]
    public function a_prompt_that_the_function_does_not_change_is_the_same_message_and_the_history_passes_unchanged(): void
    {
        $pending = $this->step($this->conversation(turns: 3));
        $earlierPrompt = fn (string $prompt): string => (string) preg_replace('/<documents>.*<\/documents>/s', 'Documents: removed.', $prompt);

        $this->assertSame($pending, $this->passedOn($pending, new CompactConversation(keepTurns: 3, earlierPrompt: $earlierPrompt)));
        $this->assertSame(0, app(CompactedSteps::class)->removedCharacters(self::InvocationId, 1));
    }

    #[Test]
    public function the_inspector_records_the_characters_that_the_function_removed_from_the_earlier_prompts(): void
    {
        $block = "<documents>\n".str_repeat('a', 500)."\n</documents>";
        $pending = $this->step([new UserMessage("{$block}\nQuestion 1"), new AssistantMessage('Answer 1'), new UserMessage("{$block}\nQuestion 2")]);
        $earlierPrompt = fn (string $prompt): string => (string) preg_replace('/<documents>.*<\/documents>/s', 'Documents: removed.', $prompt);

        $passed = $this->passedOn($pending, new CompactConversation(keepTurns: 3, earlierPrompt: $earlierPrompt));

        $this->assertSame("Documents: removed.\nQuestion 1", $passed->messages[0]->content);
        $this->assertSame(mb_strlen($block) - mb_strlen('Documents: removed.'), app(CompactedSteps::class)->removedCharacters(self::InvocationId, 1));
    }

    private function passedOn(PendingStep $pending, CompactConversation $middleware): PendingStep
    {
        $passed = null;

        $middleware->handle($pending, function (PendingStep $step) use (&$passed): StepResult {
            $passed = $step;

            return StepResult::stop();
        });

        $this->assertInstanceOf(PendingStep::class, $passed);

        return $passed;
    }

    /**
     * @param  list<Message>  $messages
     */
    private function step(array $messages): PendingStep
    {
        return new PendingStep(
            number: 1,
            isFinalStep: false,
            provider: 'anthropic',
            model: 'claude-sonnet-5-5',
            instructions: 'You are the support assistant of Oktopus.',
            messages: $messages,
            tools: [],
            schema: null,
            options: null,
            invocationId: self::InvocationId,
        );
    }

    /**
     * Each result has 31 characters, so the three kept turns have 93. A maximum of 70 removes the results of the
     * oldest kept turn only. A maximum of 0 removes each result of the kept turns, and never a result of the current
     * turn.
     */
    #[Test]
    public function above_the_maximum_the_results_of_the_oldest_kept_turn_get_the_one_line_first(): void
    {
        $messages = $this->conversation(turns: 4);

        $turns = Turns::of((new CompactConversation(keepTurns: 3, maxKeptResultCharacters: 70))->compact($messages));

        $this->assertSame(31, mb_strlen($this->results($turns[3])[0]->text()));
        $this->assertSame(
            [CompactConversation::RemovedResult, CompactConversation::RemovedResult, 'Trip 103: final fare 30.00 AED.', 'Trip 104: final fare 40.00 AED.'],
            array_map(fn (array $turn): string => $this->results($turn)[0]->text(), array_slice($turns, 0, 4)),
        );
        $this->assertSame('The final fare of trip 102 was 20.00 AED.', $turns[1][3]->content);

        $current = [
            ...$messages,
            new AssistantMessage('', new Collection([new ToolCall('call-5', 'LookupTrip', ['trip_id' => 105])])),
            new ToolResultMessage(new Collection([new ToolResult('call-5', 'LookupTrip', ['trip_id' => 105], 'Trip 105: final fare 50.00 AED.')])),
        ];
        $turns = Turns::of((new CompactConversation(keepTurns: 3, maxKeptResultCharacters: 0))->compact($current));

        $this->assertSame(CompactConversation::RemovedResult, $this->results($turns[3])[0]->text());
        $this->assertSame('Trip 105: final fare 50.00 AED.', $this->results($turns[4])[0]->text());
    }

    #[Test]
    public function without_a_maximum_or_below_it_the_kept_turns_stay_whole(): void
    {
        $messages = $this->conversation(turns: 3);

        $this->assertSame($messages, (new CompactConversation(keepTurns: 3))->compact($messages));
        $this->assertSame($messages, (new CompactConversation(keepTurns: 3, maxKeptResultCharacters: 93))->compact($messages));
    }

    /**
     * A tool result can hold documents, such as the result of a search. The function gets the name of the tool and
     * the text of each result of an earlier turn. A kept turn keeps each other result whole.
     */
    #[Test]
    public function a_tool_result_of_each_earlier_turn_passes_through_the_function_and_the_results_of_the_current_turn_stay(): void
    {
        $search = fn (string $id, string $text): ToolResultMessage => new ToolResultMessage(new Collection([new ToolResult($id, 'FindDocuments', ['query' => 'a'], $text)]));
        $messages = [
            new UserMessage('Question 1'),
            new AssistantMessage('', new Collection([new ToolCall('call-1', 'LookupTrip', ['trip_id' => 101]), new ToolCall('call-2', 'FindDocuments', ['query' => 'a'])])),
            new ToolResultMessage(new Collection([
                new ToolResult('call-1', 'LookupTrip', ['trip_id' => 101], 'Trip 101: final fare 10.00 AED.'),
                new ToolResult('call-2', 'FindDocuments', ['query' => 'a'], "<documents>\nA long text.\n</documents>"),
            ])),
            new AssistantMessage('Answer 1'),
            new UserMessage('Question 2'),
            new AssistantMessage('', new Collection([new ToolCall('call-3', 'FindDocuments', ['query' => 'a'])])),
            $search('call-3', "<documents>\nThe current text.\n</documents>"),
        ];
        $earlierResult = fn (string $tool, string $text): string => $tool === 'FindDocuments' ? 'Documents: removed.' : $text;

        $compacted = (new CompactConversation(keepTurns: 3, earlierResult: $earlierResult))->compact($messages);

        $this->assertInstanceOf(ToolResultMessage::class, $compacted[2]);
        $this->assertSame(['Trip 101: final fare 10.00 AED.', 'Documents: removed.'], $compacted[2]->toolResults->map->result->all());
        $this->assertSame(['call-1', 'call-2'], $compacted[2]->toolResults->map->id->all());
        $this->assertSame($messages[6], $compacted[6]);
        $this->assertSame($compacted, (new CompactConversation(keepTurns: 3, earlierResult: $earlierResult))->compact($compacted));
    }

    /**
     * In an old turn, each result gets the line of a removed result. A result that the function changed keeps the text
     * of the function: one line that names the documents is more useful than the line of a removed result.
     */
    #[Test]
    public function in_an_old_turn_a_result_that_the_function_changed_keeps_its_line_and_each_other_result_is_removed(): void
    {
        $messages = [
            new UserMessage('Question 1'),
            new AssistantMessage('', new Collection([new ToolCall('call-1', 'LookupTrip', ['trip_id' => 101]), new ToolCall('call-2', 'FindDocuments', ['query' => 'a'])])),
            new ToolResultMessage(new Collection([
                new ToolResult('call-1', 'LookupTrip', ['trip_id' => 101], 'Trip 101: final fare 10.00 AED.'),
                new ToolResult('call-2', 'FindDocuments', ['query' => 'a'], "<documents>\nA long text.\n</documents>"),
            ])),
            new AssistantMessage('Answer 1'),
            new UserMessage('Question 2'),
            new AssistantMessage('Answer 2'),
            new UserMessage('Question 3'),
        ];
        $earlierResult = fn (string $tool, string $text): string => $tool === 'FindDocuments' ? 'Documents: removed.' : $text;

        $compacted = (new CompactConversation(keepTurns: 1, earlierResult: $earlierResult))->compact($messages);

        $this->assertInstanceOf(ToolResultMessage::class, $compacted[2]);
        $this->assertSame([CompactConversation::RemovedResult, 'Documents: removed.'], $compacted[2]->toolResults->map->result->all());
    }

    #[Test]
    public function a_result_that_the_function_does_not_change_is_the_same_message_and_the_history_passes_unchanged(): void
    {
        $pending = $this->step($this->conversation(turns: 3));
        $earlierResult = fn (string $tool, string $text): string => $tool === 'FindDocuments' ? 'Documents: removed.' : $text;

        $this->assertSame($pending, $this->passedOn($pending, new CompactConversation(keepTurns: 3, earlierResult: $earlierResult)));
        $this->assertSame(0, app(CompactedSteps::class)->removedCharacters(self::InvocationId, 1));
    }

    /**
     * A history of turns, each with one tool call and its result, and the question of the next turn. Turn n asks
     * about trip 100 + n.
     *
     * @return list<Message>
     */
    private function conversation(int $turns, int $firstTurn = 1): array
    {
        $messages = [];

        for ($turn = $firstTurn; $turn <= $turns; $turn++) {
            $trip = 100 + $turn;
            $messages[] = new UserMessage("What was the fare of trip {$trip}?");
            $messages[] = new AssistantMessage('', new Collection([new ToolCall("call-{$turn}", 'LookupTrip', ['trip_id' => $trip])]));
            $messages[] = new ToolResultMessage(new Collection([new ToolResult("call-{$turn}", 'LookupTrip', ['trip_id' => $trip], sprintf('Trip %d: final fare %d.00 AED.', $trip, $turn * 10))]));
            $messages[] = new AssistantMessage(sprintf('The final fare of trip %d was %d.00 AED.', $trip, $turn * 10));
        }

        $messages[] = new UserMessage('What was the fare of trip '.(101 + $turns).'?');

        return $messages;
    }

    /**
     * The tool results of the third message of a turn.
     *
     * @param  list<Message>  $turn
     * @return list<ToolResult>
     */
    private function results(array $turn): array
    {
        $message = $turn[2];
        $this->assertInstanceOf(ToolResultMessage::class, $message);

        return array_values($message->toolResults->all());
    }
}
