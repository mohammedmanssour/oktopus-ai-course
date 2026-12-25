<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Responses\Data\ToolCall;
use Mockery;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\AskQuestion;
use Modules\Support\Actions\LogAnswer;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\QuestionData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Enums\SearchQuestionOrigin;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AskQuestionTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase;

    private const string QUESTION = 'Why is my final fare higher than the estimate?';

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.questions.daily_token_budget' => 1000]);
    }

    #[Test]
    public function below_the_budget_it_returns_the_answer_and_the_usage_is_the_sum_of_the_steps(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), $this->textResponse(self::AnswerText, 400, 60)]);
        RecordTokenUsage::mock()->shouldReceive('handle')->once()->with(Mockery::on(fn (User $asker): bool => $asker->is($user)), 0, 0);
        RecordTokenUsage::mock()->shouldReceive('handle')->once()->with(Mockery::on(fn (User $asker): bool => $asker->is($user)), 400, 60);

        $asked = AskQuestion::make()->handle($user, $this->question($trip->id));

        $this->assertSame(self::AnswerText, $asked->answer->text);
        $this->assertSame(2, $asked->answer->meta->steps);
    }

    #[Test]
    public function what_is_left_of_the_budget_counts_each_step_of_the_answer(): void
    {
        $user = User::factory()->create();
        SupportAgent::fake([$this->textResponse(self::AnswerText, 65, 596)]);

        $asked = AskQuestion::make()->handle($user, $this->question());

        $this->assertSame(339, $asked->tokens_left_today);
        $this->assertSame(661, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function the_agent_runs_for_the_user_who_asks_and_counts_the_tokens_for_that_user(): void
    {
        $user = User::factory()->create();
        $mock = AnswerQuestion::partialMock();
        $mock->shouldReceive('actingFor')->once()->with($user)->andReturnSelf();
        $mock->shouldReceive('countingTokensFor')->once()->with($user)->andReturnSelf();
        $mock->shouldReceive('handle')->once()->andReturn($this->answer(65, 596));

        AskQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function a_trip_of_the_user_is_named_in_the_prompt(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $this->freezeTime();
        $this->expectAnswer($user, QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp), $trip));

        AskQuestion::make()->handle($user, $this->question($trip->id));
    }

    #[Test]
    public function a_trip_of_another_user_is_not_found_before_the_budget_check_and_the_model_gets_no_request(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->paid()->create();
        RecordTokenUsage::make()->handle($user, 400, 600);
        AnswerQuestion::mock()->shouldNotReceive('handle');

        $this->expectException(ModelNotFoundException::class);

        AskQuestion::make()->handle($user, $this->question($trip->id));
    }

    #[Test]
    public function it_logs_the_answer_for_the_user_who_asks(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(65, 596);
        AnswerQuestion::partialMock()->shouldReceive('handle')->andReturn($answer);
        LogAnswer::mock()->shouldReceive('handle')->once()->with(
            Mockery::on(fn (User $asker): bool => $asker->is($user)),
            $answer,
            Mockery::on(fn (RetrievedHelpArticlesData $articles): bool => $articles->status === RetrievalStatus::Off),
            Mockery::on(fn (TurnChunks $turn): bool => $turn->searches() === 0 && $turn->articles()->slugs() === []),
            Mockery::on(fn (SearchQuestionData $search): bool => $search->origin === SearchQuestionOrigin::Own),
        );

        AskQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function the_model_gets_the_help_articles_of_the_question_and_the_log_names_them(): void
    {
        $user = User::factory()->create();
        $this->withRetrievalFor(self::QUESTION);
        $answer = $this->answer(65, 596);
        AnswerQuestion::partialMock()->shouldReceive('handle')->once()
            ->withArgs(fn (string $prompt): bool => str_contains($prompt, "<help_article slug=\"pay-an-unpaid-trip\" title=\"Settle an unpaid trip\">\nOpen the trip in the app, and tap Pay.\n</help_article>"))
            ->andReturn($answer);
        LogAnswer::mock()->shouldReceive('handle')->once()->with(
            Mockery::any(),
            $answer,
            Mockery::on(fn (RetrievedHelpArticlesData $articles): bool => $articles->slugs() === ['pay-an-unpaid-trip']),
            Mockery::on(fn (TurnChunks $turn): bool => $turn->articles()->slugs() === ['pay-an-unpaid-trip']),
            Mockery::on(fn (SearchQuestionData $search): bool => $search->origin === SearchQuestionOrigin::Own),
        );

        AskQuestion::make()->handle($user, $this->question());
    }

    /**
     * The whole path, with the agent as the only fake: the retrieval puts the article in the block, the model names
     * it and a second article, and the answer shows only the article of the turn (ADR 0041).
     */
    #[Test]
    public function the_answer_shows_a_source_only_when_the_turn_retrieved_its_article(): void
    {
        $this->withRetrievalFor(self::QUESTION);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods']);
        SupportAgent::fake([$this->textResponse("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: payment-methods]", 5400, 180)]);

        $asked = AskQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertSame('Open the trip, and tap Pay.', $asked->answer->text);
        $this->assertSame(['pay-an-unpaid-trip'], $asked->answer->sourceSlugs());
        $this->assertSame(['payment-methods'], $asked->answer->unretrieved_sources);
        $this->assertFalse($asked->answer->no_answer);
    }

    /**
     * The whole path of a search of the model (ADR 0042): the block has one article, the model searches with its own
     * query and finds a second article, and the answer shows that article as its source. The log line counts the
     * search.
     */
    #[Test]
    public function a_source_from_a_search_of_the_model_is_shown_and_the_log_line_counts_the_search(): void
    {
        $query = 'My driver cancelled the trip. Do I pay?';
        $this->withRetrievalFor(self::QUESTION, otherTexts: [$query]);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->withChunk(FakeVectors::vector([0.2, 1]))->create(['slug' => 'when-the-driver-cancels']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods']);
        SupportAgent::fake([
            new ToolCall('call-1', 'FindHelpArticles', ['query' => $query]),
            $this->textResponse("The cancellation costs you nothing.\n[SOURCE: when-the-driver-cancels]\n[SOURCE: payment-methods]", 5400, 180),
        ]);
        $log = Log::spy();

        $asked = AskQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertSame('The cancellation costs you nothing.', $asked->answer->text);
        $this->assertSame(['when-the-driver-cancels'], $asked->answer->sourceSlugs());
        $this->assertSame(['payment-methods'], $asked->answer->unretrieved_sources);
        $log->shouldHaveReceived('info')->with('The model answered a question.', Mockery::on(fn (array $context): bool => $context['help_articles'] === ['pay-an-unpaid-trip']
            && $context['help_article_searches'] === 1
            && $context['help_articles_found'] === ['when-the-driver-cancels']
            && $context['sources'] === ['when-the-driver-cancels']));
    }

    #[Test]
    public function a_refusal_has_the_flag_and_no_source_also_when_the_block_has_a_near_article(): void
    {
        $this->withRetrievalFor(self::QUESTION);
        SupportAgent::fake([$this->textResponse("I do not have information about tips.\n[SOURCE: pay-an-unpaid-trip]\n[NO_ANSWER]", 5400, 180)]);

        $asked = AskQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertSame('I do not have information about tips.', $asked->answer->text);
        $this->assertTrue($asked->answer->no_answer);
        $this->assertSame([], $asked->answer->sources);
    }

    #[Test]
    public function at_the_budget_it_throws_and_the_model_gets_no_request(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 400, 600);
        AnswerQuestion::mock()->shouldNotReceive('handle');

        $this->expectException(TokenBudgetExceededException::class);

        AskQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function the_last_answer_can_go_above_the_budget_and_then_nothing_is_left(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 400, 500);
        SupportAgent::fake([$this->textResponse(self::AnswerText, 65, 596)]);

        $asked = AskQuestion::make()->handle($user, $this->question());

        $this->assertSame(0, $asked->tokens_left_today);
        $this->assertSame(1561, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function a_call_that_fails_on_its_first_step_records_no_usage(): void
    {
        $user = User::factory()->create();
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        try {
            AskQuestion::make()->handle($user, $this->question());
            $this->fail('The action did not throw.');
        } catch (AiProviderTimeoutException) {
            $this->assertSame(0, QuestionTokenUsage::query()->count());
        }
    }

    #[Test]
    public function a_call_that_fails_on_a_later_step_keeps_the_usage_of_the_steps_that_ended(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $step = 0;
        SupportAgent::fake(function () use (&$step, $trip): ToolCall {
            if (++$step === 2) {
                throw ProviderConnectionException::forProvider('anthropic');
            }

            return new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]);
        });
        RecordTokenUsage::mock()->shouldReceive('handle')->once()->with(Mockery::on(fn (User $asker): bool => $asker->is($user)), 0, 0);

        $this->expectException(AiProviderTimeoutException::class);

        AskQuestion::make()->handle($user, $this->question($trip->id));
    }

    private function question(?int $tripId = null): QuestionData
    {
        return QuestionData::fromArray(['question' => self::QUESTION, 'trip_id' => $tripId]);
    }

    /**
     * AnswerQuestion gets this prompt, no model, and the user, and returns the answer of the helpers.
     */
    private function expectAnswer(User $user, string $prompt): void
    {
        $mock = AnswerQuestion::partialMock();
        $mock->shouldReceive('actingFor')->once()->with($user)->andReturnSelf();
        $mock->shouldNotReceive('usingModel');
        $mock->shouldReceive('handle')->once()->with($prompt)->andReturn($this->answer(65, 596));
    }
}
