<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\AskQuestion;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AskQuestionTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    private const string QUESTION = 'Why is my final fare higher than the estimate?';

    #[Test]
    public function it_returns_the_answer_of_the_model(): void
    {
        AnswerQuestion::mock()->shouldReceive('handle')->once()->with(self::QUESTION)->andReturn($this->answer(65, 596));

        $answer = AskQuestion::make()->handle(User::factory()->create(), self::QUESTION);

        $this->assertSame('The final fare uses the real time of the trip.', $answer->text);
        $this->assertSame(596, $answer->meta->output_tokens);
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
    public function a_call_that_fails_throws_and_logs_no_usage(): void
    {
        AnswerQuestion::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException);
        Log::shouldReceive('info')->never();

        $this->expectException(AiProviderUnavailableException::class);

        AskQuestion::make()->handle(User::factory()->create(), self::QUESTION);
    }
}
