<?php

namespace Modules\Support\Tests\Feature\Http\Controllers;

use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Actions\AskQuestion;
use Modules\Support\Data\AskedQuestionData;
use Modules\Support\Data\QuestionData;
use Modules\Support\Data\SourceData;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Http\Requests\StoreQuestionRequest;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Trips\Models\Trip;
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
    public function a_user_sends_a_question_and_gets_the_answer_the_usage_and_the_tokens_left(): void
    {
        $user = User::factory()->create();
        AskQuestion::mock()->shouldReceive('handle')
            ->once()
            ->withArgs(fn (User $asker, QuestionData $question): bool => $asker->is($user) && $question->question === self::QUESTION && $question->trip_id === null)
            ->andReturn($this->asked(tokensLeft: 19339));

        $this->ask($user)
            ->assertCreated()
            ->assertExactJson(['data' => [
                'text' => 'The final fare uses the real time of the trip.',
                'is_complete' => true,
                'no_answer' => false,
                'usage' => ['input_tokens' => 65, 'output_tokens' => 596],
                'tokens_left_today' => 19339,
                'sources' => [],
            ]]);
    }

    #[Test]
    public function an_answer_from_a_help_article_gives_its_sources_with_the_slug_the_title_and_the_section(): void
    {
        $asked = $this->asked();
        $asked->answer->sources = [
            SourceData::fromArray(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip', 'heading' => 'Pay in the app', 'anchor' => 'pay-in-the-app']),
            SourceData::fromArray(['slug' => 'payment-methods', 'title' => 'Add a card and select your default card']),
        ];
        AskQuestion::mock()->shouldReceive('handle')->once()->andReturn($asked);

        $this->ask(User::factory()->create())
            ->assertCreated()
            ->assertJsonPath('data.no_answer', false)
            ->assertJsonPath('data.sources', [
                ['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip', 'section' => ['heading' => 'Pay in the app', 'anchor' => 'pay-in-the-app']],
                ['slug' => 'payment-methods', 'title' => 'Add a card and select your default card', 'section' => null],
            ]);
    }

    #[Test]
    public function a_refusal_has_the_flag_and_no_source(): void
    {
        $asked = $this->asked();
        $asked->answer->text = 'I do not have information about tips.';
        $asked->answer->no_answer = true;
        AskQuestion::mock()->shouldReceive('handle')->once()->andReturn($asked);

        $this->ask(User::factory()->create())
            ->assertCreated()
            ->assertJsonPath('data.text', 'I do not have information about tips.')
            ->assertJsonPath('data.no_answer', true)
            ->assertJsonPath('data.sources', []);
    }

    #[Test]
    public function a_user_sends_a_question_about_a_trip_and_the_action_gets_the_trip(): void
    {
        $user = User::factory()->create();
        AskQuestion::mock()->shouldReceive('handle')
            ->once()
            ->withArgs(fn (User $asker, QuestionData $question): bool => $asker->is($user) && $question->trip_id === 236)
            ->andReturn($this->asked());

        $this->ask($user, tripId: 236)->assertCreated();
    }

    #[Test]
    public function a_trip_of_another_user_or_a_missing_trip_gives_404_and_the_model_gets_no_request(): void
    {
        AskQuestion::mock()->shouldReceive('handle')->andThrow((new ModelNotFoundException)->setModel(Trip::class, [236]));

        $this->ask(User::factory()->create(), tripId: 236)->assertNotFound();
    }

    #[Test]
    public function a_trip_id_that_is_not_a_number_gives_422_and_the_model_gets_no_request(): void
    {
        AskQuestion::mock()->shouldNotReceive('handle');

        $this->ask(User::factory()->create(), tripId: 'abc')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['trip_id']);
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
    public function a_user_at_the_daily_token_budget_gets_429_with_the_time_of_the_next_budget(): void
    {
        $this->travelTo('2026-12-11 18:00:00');
        AskQuestion::mock()->shouldReceive('handle')->andThrow(new TokenBudgetExceededException);

        $this->ask(User::factory()->create())
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 21600)
            ->assertJsonPath('message', 'You reached the limit of questions for today. Try again after 2026-12-12T00:00:00+00:00.');
    }

    #[Test]
    public function the_rate_limit_stops_a_user_and_not_a_different_user(): void
    {
        config(['support.questions.rate_limit_per_hour' => 2]);
        AskQuestion::mock()->shouldReceive('handle')->times(3)->andReturn($this->asked());
        $user = User::factory()->create();

        $this->ask($user)->assertCreated()->assertHeader('X-RateLimit-Remaining', 1);
        $this->ask($user)->assertCreated()->assertHeader('X-RateLimit-Remaining', 0);
        $this->ask($user)->assertTooManyRequests();

        $this->ask(User::factory()->create())->assertCreated();
    }

    /**
     * @return TestResponse<Response>
     */
    private function ask(User $user, string $question = self::QUESTION, Channel $channel = Channel::UserApp, int|string|null $tripId = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenFor($user, $channel))
            ->postJson(route('support.questions.store'), array_filter(['question' => $question, 'trip_id' => $tripId], fn (mixed $value): bool => $value !== null));
    }

    private function asked(int $tokensLeft = 19339): AskedQuestionData
    {
        return AskedQuestionData::fromArray(['answer' => $this->answer(), 'tokens_left_today' => $tokensLeft]);
    }
}
