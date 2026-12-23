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
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Users\Enums\Channel;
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
        $this->assertSame(14500, ContextLimit::tokens());
        $this->assertSame(0.8, config('support.conversations.warn_at'));
        $this->assertSame(
            (int) config('support.questions.daily_token_budget'),
            (ContextLimit::tokens() - RetrieveHelpArticles::maxTokens()) * SupportAgent::MaxSteps,
            'The limit is the part of the conversation plus the maximum of the block of help articles. One turn at the part of the conversation sends the daily token budget at most.',
        );
    }

    #[Test]
    public function before_the_question_is_known_the_estimate_reserves_the_maximum_of_the_block_of_help_articles(): void
    {
        $user = User::factory()->make();
        $estimate = ContextLimit::estimate($user, Channel::UserApp, self::Prompt);

        $this->assertSame($estimate, ContextLimit::estimateBeforeQuestion($user, Channel::UserApp, self::Prompt), 'TestCase turns the retrieval off: nothing to reserve.');

        config(['support.articles.context.limit' => 3, 'support.articles.context.max_tokens' => 2500]);

        $this->assertSame($estimate + 2500, ContextLimit::estimateBeforeQuestion($user, Channel::UserApp, self::Prompt));
        $this->assertSame($estimate, ContextLimit::estimate($user, Channel::UserApp, self::Prompt), 'The estimate of a prompt counts the articles that the prompt holds, and reserves nothing.');
    }

    #[Test]
    public function the_state_before_the_next_turn_reserves_the_block_so_a_conversation_that_is_not_full_can_take_a_question_with_articles(): void
    {
        $user = User::factory()->create();
        $conversation = new Conversation(StoredConversation::factory()->ownedBy($user)->create()->id, [new UserMessage('How much did I pay?'), new AssistantMessage('You paid 720.26 AED.')], 2);
        $without = ContextLimit::stateBefore($user, Channel::UserApp, $conversation);
        config(['support.articles.context.limit' => 3, 'support.articles.context.max_tokens' => 2500, 'support.conversations.context_limit' => (int) round($without['contextShare'] * ContextLimit::tokens()) + 2000]);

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
        $this->assertSame(0.73, ContextLimit::shareAfter($this->response([[4811, 96], [10482, 137]])));
        $this->assertSame(1.04, ContextLimit::shareAfter($this->response([[14397, 700]])));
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
