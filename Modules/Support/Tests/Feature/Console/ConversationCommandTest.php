<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Laravel\Ai\Models\ConversationMessage;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Agents\ConversationSummaryAgent;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\ConversationScript;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConversationCommandTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase;

    private const string Format = '%4s  %5s  %10s  %8s  %6s  %6s  %8s  %5s  %-7s  %s';

    private User $omar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->omar = User::factory()->create(['email' => 'omar@oktopus.test', 'timezone' => 'Asia/Dubai']);
    }

    #[Test]
    public function it_prints_one_line_for_each_turn_and_the_sums_of_the_run(): void
    {
        SupportAgent::fake([$this->textResponse('You paid 1992.91 AED.', 4811, 246), $this->textResponse('The final fare was 112.60 AED.', 5380, 290)]);

        $this->conversation(['--turns' => '2', '--force' => true])
            ->expectsOutputToContain('2 turns of omar@oktopus.test in the user app, from 2026-12-01 10:00.')
            ->expectsOutputToContain('Model: claude-sonnet-5-5. For one million tokens: input $2.00, output $10.00, read from the cache $0.10, written to the cache $2.50')
            ->expectsOutputToContain('Cost limit of this run: $1.0000.')
            ->expectsOutputToContain('Context limit: 14,500 input tokens for one step. The client warns the user from 80% of it.')
            ->expectsOutputToContain(sprintf(self::Format, 'Turn', 'Steps', 'First step', 'Input', 'Cached', 'Output', 'Cost', 'Limit', 'Summary', 'Tools'))
            ->expectsOutputToContain(sprintf(self::Format, '1', '1', '4,811', '4,811', '0.0%', '246', '$0.0121', '35%', '-', '-'))
            ->expectsOutputToContain(sprintf(self::Format, '2', '1', '5,380', '5,380', '0.0%', '290', '$0.0137', '39%', '-', '-'))
            ->expectsOutputToContain('Turns: 2 of 2. Steps: 2. Input tokens: 10,191. Output tokens: 536. Cost: $0.0257.')
            ->expectsOutputToContain('Prompt cache: 0 input tokens read (cache rate 0.0%), and 0 written.')
            ->expectsOutputToContain('No turn passed the soft threshold of the context limit.')
            ->expectsOutputToContain('The context at the start of a turn: 4,811 input tokens in turn 1, and 5,380 in turn 2. The largest step: 5,380.')
            ->expectsOutputToContain('Read its turns with ai:context:conversation')
            ->assertSuccessful();
    }

    #[Test]
    public function it_asks_before_it_starts_and_no_makes_no_request(): void
    {
        SupportAgent::fake([self::AnswerText]);

        $this->conversation(['--turns' => '1'])
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        SupportAgent::assertNeverPrompted();
    }

    #[Test]
    public function with_the_budget_it_prints_the_budget_and_stops_at_the_turn_that_the_chat_route_refuses(): void
    {
        config(['support.questions.daily_token_budget' => 5000]);
        SupportAgent::fake([$this->textResponse('You paid 1992.91 AED.', 4811, 246), self::AnswerText]);

        $this->conversation(['--count-budget' => true, '--force' => true])
            ->expectsOutputToContain('Daily token budget of the user: 5,000. Used today before this run: 0.')
            ->expectsOutputToContain('Stopped before turn 2, at the daily token budget. The chat route answers 429: "You reached the limit of questions for today.')
            ->expectsOutputToContain('Turns: 1 of 25.')
            ->expectsOutputToContain('Used today after this run: 5,057 of 5,000 tokens.')
            ->assertFailed();
    }

    #[Test]
    public function a_full_conversation_stops_the_run_with_the_state_of_the_chat_route_and_a_warning_before_it(): void
    {
        $script = ConversationScript::named('omar-long');
        $firstTurn = ContextLimit::estimate($this->omar, $script->channel, QuestionPrompt::for($script->turns[0]->text, $script->askedAt(1, $this->omar), ReadUserState::make()->handle($this->omar, Channel::UserApp)));
        config(['support.conversations.context_limit' => $firstTurn + 20]);
        SupportAgent::fake([$this->textResponse('You paid 1992.91 AED.', $firstTurn, 246), self::AnswerText]);

        $this->conversation(['--force' => true])
            ->expectsOutputToContain('Stopped before turn 2: the conversation is full. The chat route answers 409 with the code conversation_full: "This conversation is full. Start a new conversation to ask your next question."')
            ->expectsOutputToContain('The context passed the soft threshold after turn 1: the client warns the user from that turn (isAlmostFull).')
            ->assertFailed();
    }

    #[Test]
    public function it_stops_before_the_next_turn_at_the_cost_limit(): void
    {
        SupportAgent::fake([$this->textResponse('You paid 1992.91 AED.', 4811, 246), self::AnswerText]);

        $this->conversation(['--max-cost' => '0.01', '--force' => true])
            ->expectsOutputToContain('Stopped at the cost limit: $0.0121 after turn 1. The limit is $0.0100.')
            ->assertFailed();
    }

    #[Test]
    public function with_the_verbose_option_it_prints_each_answer_as_the_user_reads_it_with_its_sources(): void
    {
        $this->withRetrievalFor('How much did I pay in total since I joined Oktopus?', 'estimate-and-final-fare', HelpArticleAudience::Rider, ['What was the final fare of my trip on 18 October?']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods']);
        SupportAgent::fake([
            $this->textResponse("The final fare uses the real time of the trip.\n[SOURCE: estimate-and-final-fare]\n[SOURCE: fare-dispute-policy]\n[SOURCE: payment-methods]", 4811, 246),
            $this->textResponse("I do not have information about tips.\n[NO_ANSWER]", 5380, 290),
        ]);

        $this->conversation(['--turns' => '2', '--force' => true, '-v' => true])
            ->expectsOutputToContain('The final fare uses the real time of the trip.')
            ->expectsOutputToContain('Sources: estimate-and-final-fare.')
            ->expectsOutputToContain('Not shown, the reader cannot open them: fare-dispute-policy.')
            ->expectsOutputToContain('Not shown, the turn did not retrieve them: payment-methods.')
            ->expectsOutputToContain('Sources: none.')
            ->expectsOutputToContain('No answer: the assistant refused, and the app shows the way to a support request.')
            ->doesntExpectOutputToContain('[SOURCE:')
            ->doesntExpectOutputToContain('[NO_ANSWER]')
            ->assertSuccessful();
    }

    /**
     * The first summary covers turn 1. The answer of the assistant has the amount, and no tool ran, so the note of
     * the model is a note of the assistant. The second summary covers turn 2 only, so its note of turn 1 is dropped.
     */
    #[Test]
    public function it_names_the_conversation_summary_after_each_turn_and_adds_its_cost_and_its_notes(): void
    {
        config(['support.conversations.keep_turns' => 1, 'support.conversations.summarize_at' => 0.0]);
        SupportAgent::fake(fn (): object => $this->textResponse('You paid 1992.91 AED.', 4811, 246));
        ConversationSummaryAgent::fake(fn (): array => ['notes' => [['turn' => 1, 'source' => 'tool', 'tool' => 'ListTrips', 'text' => 'The rider paid 1992.91 AED.']], 'wishes' => [], 'open_questions' => [], 'text' => 'The rider asks about the trips.']);

        $this->conversation(['--turns' => '3', '--keep' => true, '--force' => true])
            ->expectsOutputToContain(sprintf(self::Format, '1', '1', '4,811', '4,811', '0.0%', '246', '$0.0121', '35%', '-', '-'))
            ->expectsOutputToContain(sprintf(self::Format, '2', '1', '4,811', '4,811', '0.0%', '246', '$0.0121', '35%', '1-1', '-'))
            ->expectsOutputToContain(sprintf(self::Format, '3', '1', '4,811', '4,811', '0.0%', '246', '$0.0121', '35%', '1-2', '-'))
            ->expectsOutputToContain('Conversation summaries: 2, 2 stored.')
            ->expectsOutputToContain('Conversation notes: 1 stored. Code changed the source of 1, and dropped 1.')
            ->assertSuccessful();

        $this->assertSame([1, 2], ConversationSummary::query()->orderBy('through_turn')->pluck('through_turn')->all());
    }

    #[Test]
    public function without_the_keep_option_it_deletes_the_conversation_with_its_messages_and_its_summaries(): void
    {
        config(['support.conversations.keep_turns' => 1, 'support.conversations.summarize_at' => 0.0]);
        SupportAgent::fake(fn (): object => $this->textResponse('You paid 1992.91 AED.', 4811, 246));
        ConversationSummaryAgent::fake(fn (): array => ['notes' => [], 'wishes' => [], 'open_questions' => [], 'text' => 'The rider asks about the trips.']);

        $this->conversation(['--turns' => '3', '--force' => true])
            ->expectsOutputToContain('Conversation summaries: 2, 2 stored.')
            ->assertSuccessful();

        $this->assertSame([0, 0, 0], [StoredConversation::query()->count(), ConversationMessage::query()->count(), ConversationSummary::query()->count()]);
    }

    #[Test]
    public function with_the_verbose_option_it_prints_the_answer_of_each_turn(): void
    {
        SupportAgent::fake([$this->textResponse('You paid 1992.91 AED.', 4811, 246)]);

        $this->conversation(['--turns' => '1', '--force' => true, '-v' => true])
            ->expectsOutputToContain('You paid 1992.91 AED.')
            ->assertSuccessful();
    }

    #[Test]
    public function an_unknown_script_a_model_without_a_price_and_options_that_are_not_valid_are_errors(): void
    {
        SupportAgent::fake([self::AnswerText]);

        $this->artisanCommand('support:conversation', ['script' => 'no-such-script', '--force' => true])
            ->expectsOutputToContain('does not exist.')
            ->assertFailed();
        $this->conversation(['--model' => 'claude-unknown', '--force' => true])
            ->expectsOutputToContain('No price is known for the model claude-unknown.')
            ->assertFailed();
        $this->conversation(['--turns' => 'all', '--force' => true])
            ->expectsOutputToContain('The number of turns must be a number above zero.')
            ->assertFailed();
        $this->conversation(['--max-cost' => '0', '--force' => true])
            ->expectsOutputToContain('The cost limit must be a number of USD above zero.')
            ->assertFailed();

        SupportAgent::assertNeverPrompted();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function conversation(array $parameters = []): PendingCommand
    {
        return $this->artisanCommand('support:conversation', ['script' => 'omar-long', ...$parameters]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function artisanCommand(string $name, array $parameters): PendingCommand
    {
        $command = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
