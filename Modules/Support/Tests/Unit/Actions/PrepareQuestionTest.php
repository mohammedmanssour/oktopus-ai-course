<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use LogicException;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\PrepareQuestion;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Actions\SearchHelpArticleChunksByKeyword;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use Modules\Support\Agents\SearchQuestionAgent;
use Modules\Support\Agents\SubQuestionAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Data\QuestionData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Enums\SearchQuestionOrigin;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PrepareQuestionTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    private const string QUESTION = 'Why is my final fare higher than the estimate?';

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.questions.daily_token_budget' => 1000]);
        $this->freezeTime();
    }

    #[Test]
    public function below_the_budget_it_returns_the_prompt_of_the_question(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 400, 500);

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)), PrepareQuestion::make()->handle($user, $this->question())->prompt);
    }

    #[Test]
    public function a_trip_of_the_user_is_named_in_the_prompt(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp), $trip), PrepareQuestion::make()->handle($user, $this->question($trip->id))->prompt);
    }

    #[Test]
    public function the_prompt_has_the_moment_of_the_question_in_the_time_zone_of_the_user(): void
    {
        $this->travelTo('2026-11-30 21:28:00');

        $prompt = PrepareQuestion::make()->handle(User::factory()->create(['timezone' => 'Asia/Dubai']), $this->question())->prompt;

        $this->assertStringContainsString('Asked on: Tuesday, 1 December 2026, at 01:28, in the time zone of the user: Asia/Dubai.', $prompt);
    }

    #[Test]
    public function without_a_trip_the_prompt_says_that_the_user_attached_none(): void
    {
        $prompt = PrepareQuestion::make()->handle(User::factory()->create(), $this->question())->prompt;

        $this->assertStringContainsString('The user attached no trip.', $prompt);
    }

    #[Test]
    public function a_question_that_continues_a_conversation_below_the_context_limit_passes(): void
    {
        $user = User::factory()->create();
        $conversation = new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', $this->oneTurn('How much did I pay in October?', 'You paid 720.26 AED in October.'), 2);

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)), PrepareQuestion::make()->handle($user, $this->question(), conversation: $conversation)->prompt);
    }

    #[Test]
    public function a_conversation_whose_next_turn_is_above_the_context_limit_is_full_before_the_budget_check(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 400, 600);
        $conversation = new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', $this->oneTurn('How much did I pay in October?', str_repeat('a', 40000)), 2);

        try {
            PrepareQuestion::make()->handle($user, $this->question(), conversation: $conversation);
            $this->fail('A full conversation did not throw.');
        } catch (ConversationFullException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertSame(['message' => 'This conversation is full. Start a new conversation to ask your next question.', 'code' => 'conversation_full'], $exception->render()->getData(true));
        }
    }

    #[Test]
    public function a_trip_of_another_user_is_not_found_before_the_check_of_the_context_limit(): void
    {
        config(['support.conversations.context_limit' => 100]);
        $trip = Trip::factory()->paid()->create();

        $this->expectException(ModelNotFoundException::class);

        PrepareQuestion::make()->handle(User::factory()->create(), $this->question($trip->id));
    }

    #[Test]
    public function a_trip_of_another_user_is_not_found_before_the_budget_check(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->paid()->create();
        RecordTokenUsage::make()->handle($user, 400, 600);

        $this->expectException(ModelNotFoundException::class);

        PrepareQuestion::make()->handle($user, $this->question($trip->id));
    }

    #[Test]
    public function in_the_driver_app_a_trip_that_the_user_drove_is_named_with_the_tool_of_a_driver(): void
    {
        $user = User::factory()->create();
        $driven = Trip::factory()->paid()->create(['driver_id' => $user->id]);

        $prompt = PrepareQuestion::make()->handle($user, $this->question($driven->id), Channel::DriverApp)->prompt;

        $this->assertStringContainsString("App: the driver app.\nRole of the user: driver.", $prompt);
        $this->assertStringContainsString("The user asks about trip {$driven->id}. Read it with the LookupDrivenTrip tool", $prompt);
    }

    #[Test]
    public function in_the_driver_app_a_trip_that_the_user_requested_as_a_rider_is_not_found(): void
    {
        $user = User::factory()->create();
        $requested = Trip::factory()->for($user, 'rider')->paid()->create();

        $this->expectException(ModelNotFoundException::class);

        PrepareQuestion::make()->handle($user, $this->question($requested->id), Channel::DriverApp);
    }

    #[Test]
    public function in_the_user_app_a_trip_that_the_user_drove_is_not_found(): void
    {
        $user = User::factory()->create();
        $driven = Trip::factory()->paid()->create(['driver_id' => $user->id]);

        $this->expectException(ModelNotFoundException::class);

        PrepareQuestion::make()->handle($user, $this->question($driven->id), Channel::UserApp);
    }

    #[Test]
    public function the_admin_panel_has_no_chat(): void
    {
        $this->expectException(LogicException::class);

        PrepareQuestion::make()->handle(User::factory()->create(), $this->question(), Channel::AdminPanel);
    }

    #[Test]
    public function a_trip_that_does_not_exist_is_not_found(): void
    {
        $this->expectException(ModelNotFoundException::class);

        PrepareQuestion::make()->handle(User::factory()->create(), $this->question(999999));
    }

    #[Test]
    public function at_the_budget_it_throws(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 400, 600);

        $this->expectException(TokenBudgetExceededException::class);

        PrepareQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function the_budget_of_one_user_does_not_stop_a_different_user(): void
    {
        RecordTokenUsage::make()->handle(User::factory()->create(), 400, 600);
        $user = User::factory()->create();

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)), PrepareQuestion::make()->handle($user, $this->question())->prompt);
    }

    #[Test]
    public function a_new_day_gives_a_new_budget(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 400, 600);

        $this->travelTo(now()->addDay());

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)), PrepareQuestion::make()->handle($user, $this->question())->prompt);
    }

    #[Test]
    public function the_prompt_has_the_help_articles_of_the_question_for_the_channel_and_the_result_names_them(): void
    {
        $this->withHelpArticles();
        $user = User::factory()->create();

        $prepared = PrepareQuestion::make()->handle($user, $this->question());

        $this->assertSame(['estimate-and-final-fare'], $prepared->articles->slugs());
        $this->assertSame(RetrievalStatus::Completed, $prepared->articles->status);
        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp), articles: $prepared->articles), $prepared->prompt);
        $this->assertStringContainsString('<help_article slug="estimate-and-final-fare" title="The estimate and the final fare">', $prepared->prompt);
        $this->assertStringNotContainsString('fare-dispute-policy', $prepared->prompt);
    }

    #[Test]
    public function a_question_that_the_trip_check_refuses_makes_no_search(): void
    {
        $this->withHelpArticles();
        Embeddings::fake()->preventStrayEmbeddings();
        $trip = Trip::factory()->paid()->create();

        try {
            PrepareQuestion::make()->handle(User::factory()->create(), $this->question($trip->id));
            $this->fail('A trip of another user did not throw.');
        } catch (ModelNotFoundException) {
            Embeddings::assertNothingGenerated();
        }
    }

    #[Test]
    public function the_context_limit_counts_the_help_articles(): void
    {
        $this->withHelpArticles(body: str_repeat('The final fare can be higher than the estimate. ', 40));
        $user = User::factory()->create();
        $withoutArticles = ContextLimit::estimate($user, Channel::UserApp, QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)));
        config(['support.conversations.context_limit' => $withoutArticles + 100]);

        $this->expectException(ConversationFullException::class);

        PrepareQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function a_failed_search_does_not_refuse_the_question_and_the_prompt_says_it(): void
    {
        $this->withHelpArticles();
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Rate limit exceeded.')));
        SearchHelpArticleChunksByKeyword::mock()->shouldReceive('handle')->andReturn(collect());

        $prepared = PrepareQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertSame(RetrievalStatus::Unavailable, $prepared->articles->status);
        $this->assertStringContainsString("<help_articles>\nThe search of the help articles failed for this question. No help article is available.\n</help_articles>", $prepared->prompt);
        $this->assertStringEndsWith("<support_request>\n".self::QUESTION."\n</support_request>", $prepared->prompt);
    }

    #[Test]
    public function with_the_retrieval_off_the_prompt_has_no_block_of_help_articles(): void
    {
        $prepared = PrepareQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertSame(RetrievalStatus::Off, $prepared->articles->status);
        $this->assertStringNotContainsString('help_articles', $prepared->prompt);
    }

    /**
     * The error of a wrong rewrite is wrong articles, and never a changed question (ADR 0045).
     */
    #[Test]
    public function the_search_gets_the_search_question_and_the_prompt_keeps_the_words_of_the_user(): void
    {
        $this->withHelpArticles();
        config(['support.conversations.search_question.mode' => 'written']);
        SearchQuestionAgent::fake([['question' => self::QUESTION, 'needs_help_articles' => true]])->preventStrayPrompts();

        $prepared = PrepareQuestion::make()->handle(User::factory()->create(), $this->followUp(), conversation: $this->conversation());

        $this->assertSame([self::QUESTION, SearchQuestionOrigin::Written], [$prepared->search->text, $prepared->search->origin]);
        $this->assertSame(['estimate-and-final-fare'], $prepared->articles->slugs());
        $this->assertStringEndsWith("<support_request>\nAnd why is it higher?\n</support_request>", $prepared->prompt);
        $this->assertStringNotContainsString(self::QUESTION, $prepared->prompt);
    }

    #[Test]
    public function the_parts_of_a_message_are_searched_and_the_prompt_keeps_the_words_of_the_user(): void
    {
        $this->withHelpArticles();
        config(['support.articles.sub_questions.enabled' => true]);
        FakeVectors::fake([SearchHelpArticles::normalize(self::QUESTION) => [1, 0], 'how do i tip my driver?' => [0, 1]]);
        SubQuestionAgent::fake([['questions' => [self::QUESTION, 'How do I tip my driver?']]])->preventStrayPrompts();
        $message = 'Why is it higher, and how do I tip?';

        $prepared = PrepareQuestion::make()->handle(User::factory()->create(), QuestionData::fromArray(['question' => $message]));

        $this->assertSame([self::QUESTION, 'How do I tip my driver?'], $prepared->search->parts);
        $this->assertStringContainsString($message, $prepared->prompt);
        $this->assertStringContainsString('No help article matches this part of the message: "How do I tip my driver?"', $prepared->prompt);
        $this->assertCount(1, $prepared->articles->chunks);
    }

    #[Test]
    public function a_user_at_the_budget_causes_no_request_to_the_small_model(): void
    {
        $this->withHelpArticles();
        config(['support.conversations.search_question.mode' => 'written', 'support.articles.sub_questions.enabled' => true, 'support.articles.hyde.mode' => 'replace']);
        SearchQuestionAgent::fake()->preventStrayPrompts();
        SubQuestionAgent::fake()->preventStrayPrompts();
        HypotheticalAnswerAgent::fake()->preventStrayPrompts();
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 400, 600);

        try {
            PrepareQuestion::make()->handle($user, $this->followUp(), conversation: $this->conversation());
            $this->fail('A user at the budget did not throw.');
        } catch (TokenBudgetExceededException) {
            SearchQuestionAgent::assertNeverPrompted();
            SubQuestionAgent::assertNeverPrompted();
            HypotheticalAnswerAgent::assertNeverPrompted();
        }
    }

    /**
     * The hypothetical answer is an invented rule. In the prompt, the model could give it to the user as a fact.
     */
    #[Test]
    public function the_hypothetical_answer_finds_the_article_and_is_not_in_the_prompt(): void
    {
        $this->withHelpArticles();
        config(['support.articles.hyde.mode' => 'replace']);
        $invented = 'The final fare is higher because riders pay a cash fee.';
        FakeVectors::fake([$invented => [1, 0]]);
        HypotheticalAnswerAgent::fake([$invented])->preventStrayPrompts();

        $prepared = PrepareQuestion::make()->handle(User::factory()->create(), QuestionData::fromArray(['question' => self::QUESTION]));

        $this->assertSame($invented, $prepared->search->hypothetical_answer);
        $this->assertCount(1, $prepared->articles->chunks);
        $this->assertStringContainsString(self::QUESTION, $prepared->prompt);
        $this->assertStringNotContainsString('cash fee', $prepared->prompt);
    }

    private function followUp(): QuestionData
    {
        return QuestionData::fromArray(['question' => 'And why is it higher?', 'trip_id' => null]);
    }

    private function conversation(): Conversation
    {
        return new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', $this->oneTurn('What is the final fare?', 'It is the fare after the trip.'), 2);
    }

    /**
     * Turns the retrieval on, with one article for a rider and one admin policy that is nearer to the question.
     */
    private function withHelpArticles(string $body = 'The final fare is calculated from the real distance and the real time.'): void
    {
        config(['support.articles.context.limit' => 3, 'support.articles.search.min_similarity' => 0.5]);
        FakeVectors::fake([SearchHelpArticles::normalize(self::QUESTION) => [1, 0], 'and why is it higher?' => [0, 1]]);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->withChunk(FakeVectors::vector([1, 0]))->create(['slug' => 'fare-dispute-policy']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->withChunk(FakeVectors::vector([1, 0.2]))->create([
            'slug' => 'estimate-and-final-fare',
            'title' => 'The estimate and the final fare',
            'body' => $body,
        ]);
    }

    private function question(?int $tripId = null): QuestionData
    {
        return QuestionData::fromArray(['question' => self::QUESTION, 'trip_id' => $tripId]);
    }
}
