<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\AskQuestion;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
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
        AnswerQuestion::mock()->shouldReceive('handle')->once()->with(QuestionPrompt::for(self::QUESTION))->andReturn($this->answer(65, 596));

        $asked = AskQuestion::make()->handle($user, self::QUESTION);

        $this->assertSame('The final fare uses the real time of the trip.', $asked->answer->text);
        $this->assertSame(339, $asked->tokens_left_today);
        $this->assertSame(661, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function it_logs_the_usage_and_not_the_question(): void
    {
        $user = User::factory()->create();
        AnswerQuestion::mock()->shouldReceive('handle')->andReturn($this->answer(65, 596));
        Log::shouldReceive('info')->once()->with('The model answered a question.', [
            'user_id' => $user->id,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 65,
            'output_tokens' => 596,
            'is_complete' => true,
        ]);

        AskQuestion::make()->handle($user, self::QUESTION);
    }

    #[Test]
    public function at_the_budget_it_throws_and_the_model_gets_no_request(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 600)->meta);
        AnswerQuestion::mock()->shouldNotReceive('handle');

        $this->expectException(TokenBudgetExceededException::class);

        AskQuestion::make()->handle($user, self::QUESTION);
    }

    #[Test]
    public function the_last_answer_can_go_above_the_budget_and_then_nothing_is_left(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 500)->meta);
        AnswerQuestion::mock()->shouldReceive('handle')->andReturn($this->answer(65, 596));

        $asked = AskQuestion::make()->handle($user, self::QUESTION);

        $this->assertSame(0, $asked->tokens_left_today);
        $this->assertSame(1561, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function the_budget_of_one_user_does_not_stop_a_different_user(): void
    {
        RecordTokenUsage::make()->handle(User::factory()->create(), $this->answer(400, 600)->meta);
        AnswerQuestion::mock()->shouldReceive('handle')->once()->andReturn($this->answer(65, 596));

        $asked = AskQuestion::make()->handle(User::factory()->create(), self::QUESTION);

        $this->assertSame(339, $asked->tokens_left_today);
    }

    #[Test]
    public function a_new_day_gives_a_new_budget(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(400, 600)->meta);
        AnswerQuestion::mock()->shouldReceive('handle')->once()->andReturn($this->answer(65, 596));

        $this->travelTo(now()->addDay());

        $this->assertSame(339, AskQuestion::make()->handle($user, self::QUESTION)->tokens_left_today);
    }

    #[Test]
    public function a_call_that_fails_records_no_usage(): void
    {
        $user = User::factory()->create();
        AnswerQuestion::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException);

        try {
            AskQuestion::make()->handle($user, self::QUESTION);
            $this->fail('The action did not throw.');
        } catch (AiProviderUnavailableException) {
            $this->assertSame(0, QuestionTokenUsage::query()->count());
        }
    }

    #[Test]
    public function an_answer_that_the_output_limit_cut_records_its_usage(): void
    {
        $user = User::factory()->create();
        AnswerQuestion::mock()->shouldReceive('handle')->andReturn($this->answer(65, 500, isComplete: false));

        $asked = AskQuestion::make()->handle($user, self::QUESTION);

        $this->assertFalse($asked->answer->meta->is_complete);
        $this->assertSame(565, QuestionTokenUsage::usedToday($user));
    }
}
