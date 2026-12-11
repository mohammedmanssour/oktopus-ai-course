<?php

namespace Modules\Support\Tests\Feature\Http\Controllers;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Support\Actions\AskQuestion;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Http\Requests\StoreQuestionRequest;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class QuestionsControllerTest extends TestCase
{
    use CreatesUsersWithRoles,
        MakesAnswers,
        RefreshDatabase;

    private const string QUESTION = 'Why is my final fare higher than the estimate?';

    #[Test]
    public function a_user_sends_a_question_and_gets_the_answer_and_the_usage(): void
    {
        $user = User::factory()->create();
        AskQuestion::mock()->shouldReceive('handle')
            ->once()
            ->withArgs(fn (User $asker, string $question): bool => $asker->is($user) && $question === self::QUESTION)
            ->andReturn($this->answer());

        $this->ask($user)
            ->assertCreated()
            ->assertExactJson(['data' => [
                'text' => 'The final fare uses the real time of the trip.',
                'is_complete' => true,
                'usage' => ['input_tokens' => 65, 'output_tokens' => 596],
            ]]);
    }

    #[Test]
    public function a_guest_is_unauthenticated(): void
    {
        AskQuestion::mock()->shouldNotReceive('handle');

        $this->postJson(route('support.questions.store'), ['question' => self::QUESTION])->assertUnauthorized();
    }

    #[Test]
    #[TestWith([Channel::DriverApp, Role::Driver])]
    #[TestWith([Channel::AdminPanel, Role::Admin])]
    public function a_driver_app_or_admin_panel_token_is_forbidden(Channel $channel, Role $role): void
    {
        AskQuestion::mock()->shouldNotReceive('handle');

        $this->ask($this->userWithRole($role), channel: $channel)->assertForbidden();
    }

    #[Test]
    public function a_question_that_is_too_long_gives_422_and_the_model_gets_no_request(): void
    {
        AskQuestion::mock()->shouldNotReceive('handle');

        $this->ask(User::factory()->create(), str_repeat('a', StoreQuestionRequest::MAX_LENGTH + 1))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['question']);
    }

    #[Test]
    public function an_ai_provider_that_fails_gives_503_without_the_text_of_the_provider(): void
    {
        AskQuestion::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Rate limit of org-123 exceeded.')));

        $response = $this->ask(User::factory()->create())
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'The assistant is unavailable. Try again later.');

        $this->assertStringNotContainsString('org-123', (string) $response->getContent());
    }

    #[Test]
    public function an_ai_provider_that_does_not_answer_in_time_gives_504(): void
    {
        AskQuestion::mock()->shouldReceive('handle')->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $response = $this->ask(User::factory()->create())
            ->assertStatus(504)
            ->assertJsonPath('message', 'The assistant did not answer in time. Try again.');

        $this->assertStringNotContainsString('cURL', (string) $response->getContent());
    }

    #[Test]
    public function the_rate_limit_stops_a_user_and_not_a_different_user(): void
    {
        config(['support.questions.rate_limit_per_hour' => 2]);
        AskQuestion::mock()->shouldReceive('handle')->times(3)->andReturn($this->answer());
        $user = User::factory()->create();

        $this->ask($user)->assertCreated()->assertHeader('X-RateLimit-Remaining', 1);
        $this->ask($user)->assertCreated()->assertHeader('X-RateLimit-Remaining', 0);
        $this->ask($user)->assertTooManyRequests();

        $this->ask(User::factory()->create())->assertCreated();
    }

    /**
     * @return TestResponse<Response>
     */
    private function ask(User $user, string $question = self::QUESTION, Channel $channel = Channel::UserApp): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenFor($user, $channel))
            ->postJson(route('support.questions.store'), ['question' => $question]);
    }
}
