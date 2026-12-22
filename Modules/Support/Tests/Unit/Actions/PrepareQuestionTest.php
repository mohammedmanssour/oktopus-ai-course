<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Modules\Support\Actions\PrepareQuestion;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Data\QuestionData;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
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

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)), PrepareQuestion::make()->handle($user, $this->question()));
    }

    #[Test]
    public function a_trip_of_the_user_is_named_in_the_prompt(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp), $trip), PrepareQuestion::make()->handle($user, $this->question($trip->id)));
    }

    #[Test]
    public function the_prompt_has_the_moment_of_the_question_in_the_time_zone_of_the_user(): void
    {
        $this->travelTo('2026-11-30 21:28:00');

        $prompt = PrepareQuestion::make()->handle(User::factory()->create(['timezone' => 'Asia/Dubai']), $this->question());

        $this->assertStringContainsString('Asked on: Tuesday, 1 December 2026, at 01:28, in the time zone of the user: Asia/Dubai.', $prompt);
    }

    #[Test]
    public function without_a_trip_the_prompt_says_that_the_user_attached_none(): void
    {
        $prompt = PrepareQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertStringContainsString('The user attached no trip.', $prompt);
    }

    #[Test]
    public function a_question_that_continues_a_conversation_below_the_context_limit_passes(): void
    {
        $user = User::factory()->create();
        $conversation = new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', $this->oneTurn('How much did I pay in October?', 'You paid 720.26 AED in October.'), 2);

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)), PrepareQuestion::make()->handle($user, $this->question(), conversation: $conversation));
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

        $prompt = PrepareQuestion::make()->handle($user, $this->question($driven->id), Channel::DriverApp);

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

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)), PrepareQuestion::make()->handle($user, $this->question()));
    }

    #[Test]
    public function a_new_day_gives_a_new_budget(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, 400, 600);

        $this->travelTo(now()->addDay());

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $user->now(), ReadUserState::make()->handle($user, Channel::UserApp)), PrepareQuestion::make()->handle($user, $this->question()));
    }

    private function question(?int $tripId = null): QuestionData
    {
        return QuestionData::fromArray(['question' => self::QUESTION, 'trip_id' => $tripId]);
    }
}
