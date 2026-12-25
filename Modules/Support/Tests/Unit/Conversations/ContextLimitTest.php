<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Support\BudgetTokens;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Data\UserStateData;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContextLimitTest extends TestCase
{
    use RefreshDatabase;

    private const string Prompt = 'How much did I pay in total?';

    #[Test]
    public function the_limit_and_the_soft_threshold_are_configuration_values_with_their_calculation(): void
    {
        $this->assertSame(20500, ContextLimit::tokens());
        $this->assertSame(0.8, config('support.conversations.warn_at'));
        $this->assertSame(17000 + TurnChunks::maxTokens(), ContextLimit::tokens(), 'The limit is the part of the conversation plus the budget of the help articles of a turn (ADR 0043).');
    }

    /**
     * A turn at the limit writes the prompt cache in its first step, and each later step reads it. It must leave the
     * user more than half of the day.
     */
    #[Test]
    public function one_turn_at_the_limit_uses_less_than_half_of_the_daily_token_budget(): void
    {
        $limit = ContextLimit::tokens();
        $budget = app(BudgetTokens::class);
        $first = $budget->inputTokens('claude-sonnet-5-5', new TextUsage($limit, 0, cacheWriteInputTokens: $limit));
        $next = $budget->inputTokens('claude-sonnet-5-5', new TextUsage($limit, 0, cacheReadInputTokens: $limit));

        $this->assertLessThan((int) config('support.questions.daily_token_budget') / 2, $first + $next * (SupportAgent::MaxSteps - 1));
    }

    /**
     * The start of a request grows with each tool and each rule. When a new conversation is near the threshold of its
     * summary, each turn makes a summary. This test fails before a user pays for it.
     */
    #[Test]
    public function a_new_conversation_has_room_for_history_before_its_first_summary_is_due(): void
    {
        config(['support.articles.context.limit' => 4]);
        $user = User::factory()->make();
        $threshold = ContextLimit::tokens() * (float) config('support.conversations.summarize_at');

        foreach ([Channel::UserApp, Channel::DriverApp] as $channel) {
            $prompt = QuestionPrompt::for('', $user->now(), new UserStateData([Role::Rider, Role::Driver]), channel: $channel);

            $this->assertGreaterThan(2000, $threshold - ContextLimit::estimateBeforeQuestion($user, $channel, $prompt), $channel->value);
        }
    }

    #[Test]
    public function before_the_question_is_known_the_estimate_reserves_the_budget_of_the_help_articles_of_a_turn(): void
    {
        $user = User::factory()->make();
        $estimate = ContextLimit::estimate($user, Channel::UserApp, self::Prompt);

        $this->assertSame($estimate, ContextLimit::estimateBeforeQuestion($user, Channel::UserApp, self::Prompt), 'TestCase turns the retrieval off: nothing to reserve.');

        config(['support.articles.context.limit' => 3, 'support.articles.context.max_tokens' => 1500, 'support.articles.turn.max_tokens' => 2500]);

        $this->assertSame($estimate + 2500, ContextLimit::estimateBeforeQuestion($user, Channel::UserApp, self::Prompt));
        $this->assertSame($estimate, ContextLimit::estimate($user, Channel::UserApp, self::Prompt), 'The estimate of a prompt counts the articles that the prompt holds, and reserves nothing.');
    }

    /**
     * Each mode sends its own instructions and its own tools, and it reserves its own articles.
     */
    #[Test]
    public function the_estimate_before_the_question_follows_the_retrieval_mode(): void
    {
        config(['support.articles.context.limit' => 8]);
        $user = User::factory()->make();
        $reserved = [];
        $estimates = [];

        foreach (['block', 'tool', 'block_and_tool'] as $mode) {
            config(['support.articles.mode' => $mode]);
            $estimates[$mode] = ContextLimit::estimate($user, Channel::UserApp, self::Prompt);
            $reserved[$mode] = ContextLimit::estimateBeforeQuestion($user, Channel::UserApp, self::Prompt) - $estimates[$mode];
        }

        $this->assertSame(['block' => 2500, 'tool' => 3500, 'block_and_tool' => 3500], $reserved);
        $this->assertLessThan($estimates['tool'], $estimates['block']);
        $this->assertLessThan($estimates['block_and_tool'], $estimates['block']);
    }

    #[Test]
    public function the_state_before_the_next_turn_reserves_the_block_so_a_conversation_that_is_not_full_can_take_a_question_with_articles(): void
    {
        $user = User::factory()->create();
        $conversation = new Conversation(StoredConversation::factory()->ownedBy($user)->create()->id, [new UserMessage('How much did I pay?'), new AssistantMessage('You paid 720.26 AED.')], 2);
        $without = ContextLimit::stateBefore($user, Channel::UserApp, $conversation);
        config(['support.articles.context.limit' => 3, 'support.articles.turn.max_tokens' => 2500, 'support.conversations.context_limit' => (int) round($without['contextShare'] * ContextLimit::tokens()) + 2000]);

        $state = ContextLimit::stateBefore($user, Channel::UserApp, $conversation);

        $this->assertTrue($state['isFull']);
        $this->assertGreaterThan(1.0, $state['contextShare']);
    }

    #[Test]
    public function the_estimate_of_a_turn_is_the_instructions_the_tool_definitions_of_the_channel_the_history_and_the_prompt(): void
    {
        $user = User::factory()->make();
        $agent = new SupportAgent($user, Channel::DriverApp);
        $history = [new UserMessage(str_repeat('a', 2700))];

        $withoutHistory = ContextLimit::estimate($user, Channel::DriverApp, self::Prompt);
        $withHistory = ContextLimit::estimate($user, Channel::DriverApp, self::Prompt, new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', $history, 2));

        $this->assertSame(ContextEstimate::tokens(ContextSizes::measure($agent->instructions(), [...$agent->tools()], [new UserMessage(self::Prompt)])), $withoutHistory);
        $this->assertEqualsWithDelta(1100, $withHistory - $withoutHistory, 1);
    }

    #[Test]
    public function the_estimate_measures_the_history_after_compaction_with_the_newest_summary(): void
    {
        config(['support.conversations.keep_turns' => 1]);
        $history = [];

        foreach (range(1, 4) as $turn) {
            array_push($history, new UserMessage("Question {$turn}."), new AssistantMessage(str_repeat('a', 2700)));
        }

        $conversation = new Conversation(StoredConversation::factory()->create()->id, $history, 5);
        $before = ContextLimit::estimate(null, Channel::UserApp, self::Prompt, $conversation);
        ConversationSummary::factory()->create(['conversation_id' => $conversation->id, 'through_turn' => 3]);
        $after = ContextLimit::estimate(null, Channel::UserApp, self::Prompt, $conversation);

        $this->assertGreaterThan(2500, $before - $after);
    }

    #[Test]
    public function a_turn_at_or_below_the_limit_passes_and_a_turn_above_it_is_a_full_conversation(): void
    {
        $user = User::factory()->make();
        $estimate = ContextLimit::estimate($user, Channel::UserApp, self::Prompt);

        config(['support.conversations.context_limit' => $estimate]);
        ContextLimit::check($user, Channel::UserApp, self::Prompt);

        config(['support.conversations.context_limit' => $estimate - 1]);
        $this->expectException(ConversationFullException::class);
        ContextLimit::check($user, Channel::UserApp, self::Prompt);
    }

    #[Test]
    public function the_share_after_a_run_is_the_real_input_of_its_last_step_plus_its_answer(): void
    {
        $this->assertSame(0.52, ContextLimit::shareAfter($this->response([[4811, 96], [10482, 137]])));
        $this->assertSame(1.04, ContextLimit::shareAfter($this->response([[20600, 700]])));
        $this->assertSame(0.0, ContextLimit::shareAfter($this->response([])));
    }

    #[Test]
    public function the_conversation_is_almost_full_from_the_soft_threshold(): void
    {
        $this->assertFalse(ContextLimit::isAlmostFull(0.79));
        $this->assertTrue(ContextLimit::isAlmostFull(0.8));
        $this->assertTrue(ContextLimit::isAlmostFull(1.05));
    }

    /**
     * @param  list<array{int, int}>  $steps  the input and the output tokens of each step
     */
    private function response(array $steps): AgentResponse
    {
        $meta = new Meta('anthropic', 'claude-sonnet-5-5');
        $response = new AgentResponse('invocation-1', '', new TextUsage, $meta);
        $response->steps = new Collection(array_map(fn (array $step): Step => new Step('', [], [], FinishReason::Stop, new TextUsage($step[0], $step[1]), $meta, '', []), $steps));

        return $response;
    }
}
