<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Support\Actions\PrepareQuestion;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Data\QuestionData;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Trips\Models\Trip;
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
    }

    #[Test]
    public function below_the_budget_it_returns_the_prompt_of_the_question(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 500)->meta);

        $this->assertSame(QuestionPrompt::for(self::QUESTION), PrepareQuestion::make()->handle($user, $this->question()));
    }

    #[Test]
    public function a_trip_of_the_user_is_named_in_the_prompt(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();

        $this->assertSame(QuestionPrompt::for(self::QUESTION, $trip), PrepareQuestion::make()->handle($user, $this->question($trip->id)));
    }

    #[Test]
    public function without_a_trip_the_prompt_says_that_the_user_attached_none(): void
    {
        $prompt = PrepareQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertStringContainsString('The user attached no trip.', $prompt);
    }

    #[Test]
    public function a_trip_of_another_user_is_not_found_before_the_budget_check(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->paid()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 600)->meta);

        $this->expectException(ModelNotFoundException::class);

        PrepareQuestion::make()->handle($user, $this->question($trip->id));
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
        RecordTokenUsage::make()->handle($user, $this->answer(400, 600)->meta);

        $this->expectException(TokenBudgetExceededException::class);

        PrepareQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function the_budget_of_one_user_does_not_stop_a_different_user(): void
    {
        RecordTokenUsage::make()->handle(User::factory()->create(), $this->answer(400, 600)->meta);

        $this->assertSame(QuestionPrompt::for(self::QUESTION), PrepareQuestion::make()->handle(User::factory()->create(), $this->question()));
    }

    #[Test]
    public function a_new_day_gives_a_new_budget(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 600)->meta);

        $this->travelTo(now()->addDay());

        $this->assertSame(QuestionPrompt::for(self::QUESTION), PrepareQuestion::make()->handle($user, $this->question()));
    }

    private function question(?int $tripId = null): QuestionData
    {
        return QuestionData::fromArray(['question' => self::QUESTION, 'trip_id' => $tripId]);
    }
}
