<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\AskQuestion;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Data\QuestionData;
use Modules\Support\Data\ToolCallData;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AskQuestionTest extends TestCase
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
    public function below_the_budget_it_returns_the_answer_and_records_the_usage(): void
    {
        $user = User::factory()->create();
        $this->expectAnswer($user, QuestionPrompt::for(self::QUESTION));

        $asked = AskQuestion::make()->handle($user, $this->question());

        $this->assertSame('The final fare uses the real time of the trip.', $asked->answer->text);
        $this->assertSame(339, $asked->tokens_left_today);
        $this->assertSame(661, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function the_agent_runs_for_the_user_who_asks(): void
    {
        $user = User::factory()->create();
        $mock = AnswerQuestion::partialMock();
        $mock->shouldReceive('actingFor')->once()->with($user)->andReturnSelf();
        $mock->shouldReceive('handle')->once()->andReturn($this->answer(65, 596));

        AskQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function a_trip_of_the_user_is_named_in_the_prompt(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $this->expectAnswer($user, QuestionPrompt::for(self::QUESTION, $trip));

        AskQuestion::make()->handle($user, $this->question($trip->id));
    }

    #[Test]
    public function without_a_trip_the_prompt_says_that_the_user_attached_none(): void
    {
        $user = User::factory()->create();
        $this->expectAnswer($user, QuestionPrompt::for(self::QUESTION, null));

        AskQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function a_trip_of_another_user_is_not_found_before_the_budget_check_and_the_model_gets_no_request(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->paid()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 600)->meta);
        AnswerQuestion::mock()->shouldNotReceive('handle');

        $this->expectException(ModelNotFoundException::class);

        AskQuestion::make()->handle($user, $this->question($trip->id));
    }

    #[Test]
    public function a_trip_that_does_not_exist_is_not_found(): void
    {
        AnswerQuestion::mock()->shouldNotReceive('handle');

        $this->expectException(ModelNotFoundException::class);

        AskQuestion::make()->handle(User::factory()->create(), $this->question(999999));
    }

    #[Test]
    public function it_logs_the_usage_and_the_steps_and_not_the_question(): void
    {
        $user = User::factory()->create();
        AnswerQuestion::partialMock()->shouldReceive('handle')->andReturn($this->answer(65, 596));
        Log::shouldReceive('info')->once()->with('The model answered a question.', [
            'user_id' => $user->id,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 65,
            'output_tokens' => 596,
            'is_complete' => true,
            'steps' => 1,
            'tool_calls' => 0,
            'reached_step_limit' => false,
        ]);

        AskQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function an_answer_at_the_step_limit_is_a_warning_in_the_log_and_its_usage_is_recorded(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(77527, 1001, isComplete: false, reachedStepLimit: true);
        $answer->meta->steps = 5;
        $answer->meta->tool_calls = 6;
        AnswerQuestion::partialMock()->shouldReceive('handle')->andReturn($answer);
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::type('array'));
        Log::shouldReceive('warning')->once()->with('An answer reached the step limit of the agent.', [
            'user_id' => $user->id,
            'steps' => 5,
            'tool_calls' => 6,
            'input_tokens' => 77527,
        ]);

        $asked = AskQuestion::make()->handle($user, $this->question());

        $this->assertFalse($asked->answer->meta->is_complete);
        $this->assertSame(77527 + 1001, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function it_logs_each_tool_call_with_its_arguments(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(9100, 420);
        $answer->meta->steps = 3;
        $answer->meta->tool_calls = 2;
        $answer->tool_calls = [
            ToolCallData::fromArray(['name' => 'ListTrips', 'arguments' => ['status' => 'cancelled', 'limit' => 50]]),
            ToolCallData::fromArray(['name' => 'ListTrips', 'arguments' => ['status' => 'cancelled', 'limit' => 20]]),
        ];
        AnswerQuestion::partialMock()->shouldReceive('handle')->andReturn($answer);
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::type('array'));
        Log::shouldReceive('info')->once()->with('The model called a tool.', ['user_id' => $user->id, 'name' => 'ListTrips', 'arguments' => ['status' => 'cancelled', 'limit' => 50]]);
        Log::shouldReceive('info')->once()->with('The model called a tool.', ['user_id' => $user->id, 'name' => 'ListTrips', 'arguments' => ['status' => 'cancelled', 'limit' => 20]]);

        AskQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function at_the_budget_it_throws_and_the_model_gets_no_request(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 600)->meta);
        AnswerQuestion::mock()->shouldNotReceive('handle');

        $this->expectException(TokenBudgetExceededException::class);

        AskQuestion::make()->handle($user, $this->question());
    }

    #[Test]
    public function the_last_answer_can_go_above_the_budget_and_then_nothing_is_left(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 500)->meta);
        AnswerQuestion::partialMock()->shouldReceive('handle')->andReturn($this->answer(65, 596));

        $asked = AskQuestion::make()->handle($user, $this->question());

        $this->assertSame(0, $asked->tokens_left_today);
        $this->assertSame(1561, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function the_budget_of_one_user_does_not_stop_a_different_user(): void
    {
        RecordTokenUsage::make()->handle(User::factory()->create(), $this->answer(400, 600)->meta);
        AnswerQuestion::partialMock()->shouldReceive('handle')->once()->andReturn($this->answer(65, 596));

        $asked = AskQuestion::make()->handle(User::factory()->create(), $this->question());

        $this->assertSame(339, $asked->tokens_left_today);
    }

    #[Test]
    public function a_new_day_gives_a_new_budget(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 600)->meta);
        AnswerQuestion::partialMock()->shouldReceive('handle')->once()->andReturn($this->answer(65, 596));

        $this->travelTo(now()->addDay());

        $this->assertSame(339, AskQuestion::make()->handle($user, $this->question())->tokens_left_today);
    }

    #[Test]
    public function a_call_that_fails_records_no_usage(): void
    {
        $user = User::factory()->create();
        AnswerQuestion::partialMock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException);

        try {
            AskQuestion::make()->handle($user, $this->question());
            $this->fail('The action did not throw.');
        } catch (AiProviderUnavailableException) {
            $this->assertSame(0, QuestionTokenUsage::query()->count());
        }
    }

    #[Test]
    public function an_answer_that_the_output_limit_cut_records_its_usage(): void
    {
        $user = User::factory()->create();
        AnswerQuestion::partialMock()->shouldReceive('handle')->andReturn($this->answer(65, 500, isComplete: false));

        $asked = AskQuestion::make()->handle($user, $this->question());

        $this->assertFalse($asked->answer->meta->is_complete);
        $this->assertSame(565, QuestionTokenUsage::usedToday($user));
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
