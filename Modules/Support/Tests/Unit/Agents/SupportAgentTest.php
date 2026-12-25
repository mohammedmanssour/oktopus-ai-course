<?php

namespace Modules\Support\Tests\Unit\Agents;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\RepairToolCalls;
use Laravel\Ai\Attributes\WithoutBroadcasting;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult as ToolResultData;
use Laravel\Ai\Streaming\Events\ToolResult;
use Modules\Ai\Context\StepInstruction;
use Modules\Ai\Middleware\AnswerOnTheLastStep;
use Modules\Ai\Middleware\CompactConversation;
use Modules\Ai\Middleware\InspectContext;
use Modules\Ai\Middleware\LimitContext;
use Modules\Ai\Models\ContextStep;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Agents\SupportInstructions;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Data\AnswerData;
use Modules\Support\Enums\SupportTask;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Support\Prompts\UserText;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tools\FindHelpArticles;
use Modules\Support\Tools\ListTrips;
use Modules\Support\Tools\LookupPayments;
use Modules\Support\Tools\LookupTrip;
use Modules\Support\Tools\ToolSet;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionProperty;
use Tests\TestCase;

class SupportAgentTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    #[Test]
    public function its_instructions_are_the_parts_of_its_channel_and_its_task(): void
    {
        $this->assertSame(SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->text, (new SupportAgent)->instructions());
        $this->assertSame(
            SupportInstructions::for(Channel::DriverApp, SupportTask::Draft)->text,
            (new SupportAgent(User::factory()->make(), Channel::DriverApp, SupportTask::Draft))->instructions(),
        );
    }

    #[Test]
    public function its_instructions_name_the_tags_that_the_prompt_uses(): void
    {
        $instructions = (new SupportAgent)->instructions();

        $this->assertStringContainsString(UserText::OpeningTag, $instructions);
        $this->assertStringContainsString(UserText::ClosingTag, $instructions);
    }

    #[Test]
    public function its_instructions_name_each_tool_of_its_tool_set(): void
    {
        foreach ([Channel::UserApp, Channel::DriverApp] as $channel) {
            foreach (SupportTask::cases() as $task) {
                $agent = new SupportAgent(User::factory()->make(), $channel, $task);

                foreach ($agent->tools() as $tool) {
                    $this->assertStringContainsString(class_basename($tool), $agent->instructions(), "{$channel->value} {$task->value}");
                }
            }
        }
    }

    #[Test]
    public function the_version_of_its_instructions_is_eight_characters_of_their_hash(): void
    {
        $agent = new SupportAgent;

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $agent->instructionsVersion());
        $this->assertSame(substr(hash('sha256', $agent->instructions()), 0, 8), $agent->instructionsVersion());
        $this->assertNotSame($agent->instructionsVersion(), (new SupportAgent(channel: Channel::UserApp, task: SupportTask::Draft))->instructionsVersion());
    }

    #[Test]
    public function a_broadcast_of_its_run_does_not_have_the_results_of_the_tools(): void
    {
        $this->assertSame([ToolResult::class], WithoutBroadcasting::eventsFor(new SupportAgent));
    }

    #[Test]
    public function it_counts_tokens_for_nobody_until_an_action_names_a_user(): void
    {
        $user = User::factory()->make();
        $tokenUser = User::factory()->make();

        $this->assertNull((new SupportAgent($user))->tokenUser());
        $this->assertSame($tokenUser, (new SupportAgent($user))->countsTokensFor($tokenUser)->tokenUser());
    }

    #[Test]
    public function with_a_user_and_no_channel_it_has_the_tools_of_a_direct_answer_in_the_user_app(): void
    {
        $tools = [...(new SupportAgent(User::factory()->make()))->tools()];

        $this->assertCount(4, $tools);
        $this->assertInstanceOf(LookupTrip::class, $tools[0]);
        $this->assertInstanceOf(ListTrips::class, $tools[1]);
        $this->assertInstanceOf(LookupPayments::class, $tools[2]);
        $this->assertInstanceOf(FindHelpArticles::class, $tools[3]);
    }

    /**
     * The SDK can build the tools of an agent more than one time in a run. Each search tool must count in the same
     * object, and the action must read that object after the run (ADR 0042).
     */
    #[Test]
    public function each_search_tool_of_one_agent_gets_the_same_chunks_of_the_run(): void
    {
        $turn = TurnChunks::none();
        $agent = new SupportAgent(User::factory()->make(), turn: $turn);
        $withoutTurn = new SupportAgent(User::factory()->make());

        $search = fn (SupportAgent $agent): object => array_values(array_filter([...$agent->tools()], fn (object $tool): bool => $tool instanceof FindHelpArticles))[0];
        $turnOf = fn (object $tool): TurnChunks => (new ReflectionProperty($tool, 'turn'))->getValue($tool);

        $this->assertSame($turn, $agent->turn());
        $this->assertSame($turn, $turnOf($search($agent)));
        $this->assertSame($turnOf($search($withoutTurn)), $turnOf($search($withoutTurn)));
        $this->assertSame($withoutTurn->turn(), $turnOf($search($withoutTurn)));
        $this->assertNotSame($turn, $withoutTurn->turn());
    }

    #[Test]
    public function its_tools_are_the_tool_set_of_its_channel_and_its_task(): void
    {
        $user = User::factory()->make();

        foreach ([Channel::UserApp, Channel::DriverApp, Channel::AdminPanel] as $channel) {
            foreach (SupportTask::cases() as $task) {
                $this->assertSame(
                    array_map(class_basename(...), ToolSet::for($user, $channel, $task)),
                    array_map(class_basename(...), [...(new SupportAgent($user, $channel, $task))->tools()]),
                    "{$channel->value}, {$task->value}",
                );
            }
        }
    }

    #[Test]
    public function the_description_of_each_tool_of_the_user_app_names_the_other_tools(): void
    {
        // The search tool is in each app, so its description names no tool of one app, and no tool names it: the
        // part `tools-articles-block-and-tool` of the instructions says when to search.
        $tools = array_values(array_filter([...(new SupportAgent(User::factory()->make()))->tools()], fn (object $tool): bool => ! $tool instanceof FindHelpArticles));
        $names = array_map(class_basename(...), $tools);

        foreach ($tools as $tool) {
            $this->assertInstanceOf(Tool::class, $tool);

            foreach (array_diff($names, [class_basename($tool)]) as $other) {
                $this->assertStringContainsString($other, $tool->description(), class_basename($tool).' does not name '.$other);
            }
        }
    }

    #[Test]
    public function its_step_limit_is_five_steps(): void
    {
        $attributes = (new ReflectionClass(SupportAgent::class))->getAttributes(MaxSteps::class);

        $this->assertCount(1, $attributes);
        $this->assertSame(5, SupportAgent::MaxSteps);
        $this->assertSame(SupportAgent::MaxSteps, $attributes[0]->newInstance()->value);
    }

    #[Test]
    public function it_caches_its_tool_definitions_and_its_instructions_with_the_default_lifetime(): void
    {
        $options = TextGenerationOptions::forAgent(new SupportAgent);

        $this->assertInstanceOf(CacheToolDefinitions::class, $options->cacheToolDefinitions);
        $this->assertInstanceOf(CacheInstructions::class, $options->cacheInstructions);
        $this->assertNull($options->cacheToolDefinitions->ttl);
        $this->assertNull($options->cacheInstructions->ttl);
    }

    #[Test]
    public function with_anthropic_it_puts_a_cache_marker_on_the_messages_when_the_configuration_says_so(): void
    {
        config(['support.cache.history' => true]);

        $this->assertSame(['cache_control' => ['type' => 'ephemeral']], (new SupportAgent)->providerOptions(Lab::Anthropic));
        $this->assertSame(['cache_control' => ['type' => 'ephemeral']], TextGenerationOptions::forAgent(new SupportAgent)->providerOptions(Lab::Anthropic));

        config(['support.cache.history' => false]);

        $this->assertSame([], (new SupportAgent)->providerOptions(Lab::Anthropic));
    }

    #[Test]
    public function a_different_ai_provider_gets_no_cache_marker_for_the_messages(): void
    {
        config(['support.cache.history' => true]);

        $this->assertSame([], (new SupportAgent)->providerOptions(Lab::Bedrock));
        $this->assertSame([], (new SupportAgent)->providerOptions(Lab::OpenAI));
        $this->assertSame([], (new SupportAgent)->providerOptions('a-provider-of-a-later-module'));
    }

    #[Test]
    public function it_repairs_a_tool_call_with_a_name_that_no_tool_has(): void
    {
        $this->assertTrue(RepairToolCalls::isAppliedTo(new SupportAgent));
    }

    #[Test]
    public function on_the_last_step_it_answers_and_calls_no_tool_and_compaction_comes_before_the_limit_and_the_inspector(): void
    {
        $middleware = (new SupportAgent)->middleware();

        $this->assertCount(4, $middleware);
        $this->assertInstanceOf(AnswerOnTheLastStep::class, $middleware[0]);
        $this->assertInstanceOf(CompactConversation::class, $middleware[1]);
        $this->assertSame(self::settings(new CompactConversation((int) config('support.conversations.keep_turns'), maxKeptResultCharacters: (int) config('support.conversations.max_kept_result_characters'))), self::settings($middleware[1]));
        $this->assertEquals(new LimitContext(ContextLimit::tokens()), $middleware[2]);
        $this->assertInstanceOf(InspectContext::class, $middleware[3]);
    }

    #[Test]
    public function the_compaction_of_a_conversation_has_its_newest_summary(): void
    {
        $conversation = new Conversation(StoredConversation::factory()->create()->id, turn: 9, firstTurn: 7);
        $summary = ConversationSummary::factory()->create(['conversation_id' => $conversation->id, 'through_turn' => 6]);
        ConversationSummary::factory()->create(['through_turn' => 9]);

        $this->assertSame(self::settings(new CompactConversation(3, $summary->block(), 6, 3000, 7)), self::settings((new SupportAgent)->continues($conversation)->compaction()));
        $this->assertSame(self::settings(new CompactConversation(3, maxKeptResultCharacters: 3000)), self::settings((new SupportAgent)->continues(new Conversation(StoredConversation::factory()->create()->id))->compaction()));
    }

    #[Test]
    public function the_compaction_makes_the_help_articles_of_an_earlier_turn_one_line_and_keeps_the_block_of_the_current_turn(): void
    {
        $block = "<help_articles>\n<help_article slug=\"pay-an-unpaid-trip\" title=\"Settle an unpaid trip\">\nOpen the trip in the app.\n</help_article>\n</help_articles>";
        $earlier = "Task.\n\n{$block}\n\n<support_request>\nHow do I pay it?\n</support_request>";
        $current = "Task.\n\n{$block}\n\n<support_request>\nWith which card?\n</support_request>";

        $compacted = (new SupportAgent)->compaction()->compact([...$this->oneTurn($earlier, 'Open trip 260 in the app.'), new UserMessage($current)]);

        $this->assertSame(HelpArticlesBlock::asOneLine($earlier), $compacted[0]->content);
        $this->assertStringContainsString('Help articles of that turn: pay-an-unpaid-trip.', (string) $compacted[0]->content);
        $this->assertSame('Open trip 260 in the app.', $compacted[1]->content);
        $this->assertSame($current, $compacted[2]->content);
    }

    /**
     * The result of a search of an earlier turn is one line with its slugs (ADR 0042), also in a kept turn: a new
     * question gets its own block, and the model can search again. A result of a tool of the data stays whole in a
     * kept turn. The result of a search of the current turn stays.
     */
    #[Test]
    public function the_compaction_makes_a_search_result_of_an_earlier_turn_one_line_and_keeps_the_results_of_the_current_turn(): void
    {
        $found = "<help_articles>\n<help_article slug=\"when-the-driver-cancels\" title=\"When your driver cancels the trip\">\nThe cancellation costs you nothing.\n</help_article>\n</help_articles>";
        $results = fn (string $prefix): ToolResultMessage => new ToolResultMessage(new Collection([
            new ToolResultData("{$prefix}-1", 'LookupTrip', ['trip_id' => 280], 'Trip 280. Status: cancelled.'),
            new ToolResultData("{$prefix}-2", 'FindHelpArticles', ['query' => 'My driver cancelled the trip. Do I pay?'], $found),
        ]));
        $calls = fn (string $prefix): AssistantMessage => new AssistantMessage('', new Collection([
            new ToolCall("{$prefix}-1", 'LookupTrip', ['trip_id' => 280]),
            new ToolCall("{$prefix}-2", 'FindHelpArticles', ['query' => 'My driver cancelled the trip. Do I pay?']),
        ]));

        $compacted = (new SupportAgent)->compaction()->compact([
            new UserMessage('What happened to my last trip?'), $calls('a'), $results('a'), new AssistantMessage('It costs you nothing.'),
            new UserMessage('And the one before it?'), $calls('b'), $results('b'),
        ]);

        $this->assertInstanceOf(ToolResultMessage::class, $compacted[2]);
        $this->assertSame(['Trip 280. Status: cancelled.', 'Help articles of that search: when-the-driver-cancels.'], $compacted[2]->toolResults->map->result->all());
        $this->assertInstanceOf(ToolResultMessage::class, $compacted[6]);
        $this->assertSame(['Trip 280. Status: cancelled.', $found], $compacted[6]->toolResults->map->result->all());
    }

    /**
     * The settings of a compaction that a test can compare: each value of its constructor, without the function for
     * the prompt of an earlier turn. Two closures are never the same object.
     *
     * @return array<string, mixed>
     */
    private static function settings(CompactConversation $compaction): array
    {
        $settings = [];

        foreach ((new ReflectionClass($compaction))->getProperties() as $property) {
            if (! in_array($property->getName(), ['earlierPrompt', 'earlierResult'], true)) {
                $settings[$property->getName()] = $property->getValue($compaction);
            }
        }

        return $settings;
    }

    #[Test]
    public function without_a_conversation_it_has_no_history(): void
    {
        $this->assertSame([], (new SupportAgent)->messages());
    }

    #[Test]
    public function with_a_conversation_the_model_gets_the_history_before_the_prompt_and_the_inspector_names_the_conversation_and_the_turn(): void
    {
        config(['inspector.enabled' => true]);
        $user = User::factory()->create();
        $conversation = new Conversation(StoredConversation::factory()->ownedBy($user)->create()->id, $this->oneTurn('How much did I pay in October?', 'You paid 720.26 AED in October.'), 2);
        SupportAgent::fake([self::AnswerText]);

        $agent = (new SupportAgent($user))->continues($conversation);
        $agent->prompt('And in November?');

        $this->assertSame($conversation->history, $agent->messages());
        $step = ContextStep::query()->sole();
        $this->assertSame([$conversation->id, 2], [$step->conversation_id, $step->turn]);
        $this->assertSame(mb_strlen('How much did I pay in October?') + mb_strlen('You paid 720.26 AED in October.'), $step->sizes['history_messages']);
        $this->assertSame(mb_strlen('And in November?'), $step->sizes['user_messages']);
    }

    #[Test]
    public function with_a_conversation_the_sdk_stores_the_turn_for_the_user_and_writes_no_conversation_row(): void
    {
        $user = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($user)->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), self::AnswerText]);

        (new SupportAgent($user))->continues(new Conversation($stored->id))->prompt('Why is my fare higher?');

        $rows = $stored->messages()->orderBy('id')->get();
        $this->assertSame(['user', 'assistant'], $rows->pluck('role')->all());
        $this->assertSame([$user->id, $user->id], $rows->pluck('participant_id')->all());
        $this->assertSame('Why is my fare higher?', $rows[0]->content);
        $this->assertSame(['LookupTrip', 'call-1'], [$rows[1]->steps[0]['tool_calls'][0]['name'], $rows[1]->steps[0]['tool_calls'][0]['id']]);
        $this->assertSame(self::AnswerText, $rows[1]->content);
        $this->assertSame(1, StoredConversation::query()->count());
        ConversationTitleAgent::assertNeverPrompted();
    }

    #[Test]
    public function without_a_conversation_the_sdk_stores_nothing(): void
    {
        SupportAgent::fake([self::AnswerText]);

        (new SupportAgent(User::factory()->create()))->prompt('Why is my fare higher?');

        $this->assertSame([0, 0], [StoredConversation::query()->count(), ConversationMessage::query()->count()]);
    }

    #[Test]
    public function a_step_above_the_context_limit_ends_the_run_with_an_answer_that_is_not_complete(): void
    {
        config(['inspector.enabled' => true, 'support.conversations.context_limit' => 100]);
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([self::AnswerText, new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id])]);

        $response = (new SupportAgent($user))->prompt('Why is my fare higher?');

        $answer = AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps);
        $this->assertSame(1, $answer->meta->steps);
        $this->assertTrue($answer->meta->reached_context_limit);
        $this->assertFalse($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
        $this->assertTrue(ContextStep::query()->sole()->limited);
    }

    #[Test]
    public function on_the_last_step_the_paragraph_of_the_middleware_comes_after_the_last_message_and_the_instructions_stay_the_same(): void
    {
        $agent = new SupportAgent(User::factory()->make());
        $passed = null;

        $lastStep = $agent->middleware()[0];
        $this->assertInstanceOf(AnswerOnTheLastStep::class, $lastStep);

        $lastStep->handle(
            new PendingStep(number: 4, isFinalStep: true, provider: 'anthropic', model: 'claude-sonnet-5-5', instructions: $agent->instructions(), messages: [], tools: [...$agent->tools()], schema: null, options: null),
            function (PendingStep $step) use (&$passed): StepResult {
                $passed = $step;

                return StepResult::stop();
            },
        );

        $this->assertInstanceOf(PendingStep::class, $passed);
        $this->assertSame($agent->instructions(), $passed->instructions);
        $this->assertInstanceOf(StepInstruction::class, $passed->messages[array_key_last($passed->messages)]);
        $this->assertStringEndsWith(AnswerOnTheLastStep::Instruction, (string) $passed->messages[array_key_last($passed->messages)]->content);
    }

    #[Test]
    public function the_inspector_records_each_step_of_a_run_with_the_user_the_channel_and_the_task_and_the_id_of_the_response(): void
    {
        config(['inspector.enabled' => true]);
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), $this->textResponse(self::AnswerText, 5400, 180)]);

        $response = (new SupportAgent($user))->prompt('Why is my fare higher?');

        $steps = ContextStep::query()->orderBy('step')->get();
        $this->assertSame([1, 2], $steps->pluck('step')->all());
        $this->assertSame([$response->invocationId], $steps->pluck('invocation_id')->unique()->values()->all());
        $this->assertSame($response->invocationId, AnswerData::fromAgentResponse($response)->meta->invocation_id);
        $this->assertSame([$user->id], $steps->pluck('user_id')->unique()->values()->all());
        $this->assertSame(['user-app'], $steps->pluck('channel')->unique()->values()->all());
        $this->assertSame(['answer'], $steps->pluck('task')->unique()->values()->all());
        $this->assertSame(SupportAgent::class, $steps[0]->agent);
        $this->assertSame(['LookupTrip', 'ListTrips', 'LookupPayments', 'FindHelpArticles'], $steps[0]->tools_offered);
        $this->assertSame(['LookupTrip'], $steps[0]->tool_calls);
        $this->assertSame([], $steps[1]->tool_calls);
        $this->assertSame([5400, 180], [$steps[1]->input_tokens, $steps[1]->output_tokens]);
        $this->assertSame(['LookupTrip'], array_keys($steps[1]->sizes['tool_results']));
        $this->assertSame([], $steps[0]->sizes['tool_results']);
    }

    #[Test]
    public function the_inspector_records_the_tool_set_of_a_draft_in_the_driver_app(): void
    {
        config(['inspector.enabled' => true]);
        $driver = User::factory()->create();
        SupportAgent::fake([$this->textResponse(self::AnswerText, 5200, 120)]);

        (new SupportAgent($driver, Channel::DriverApp, SupportTask::Draft))->prompt('The app sets me offline.');

        $step = ContextStep::query()->sole();
        $this->assertSame(['driver-app', 'draft'], [$step->channel, $step->task]);
        $this->assertSame(['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus', 'FindHelpArticles', 'ListSupportRequests'], $step->tools_offered);
    }

    #[Test]
    public function without_a_user_it_has_no_tool(): void
    {
        $this->assertSame([], [...(new SupportAgent)->tools()]);
        $this->assertSame([], [...(new SupportAgent(null, Channel::DriverApp, SupportTask::Draft))->tools()]);
    }
}
