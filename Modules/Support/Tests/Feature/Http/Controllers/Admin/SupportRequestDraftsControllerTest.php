<?php

namespace Modules\Support\Tests\Feature\Http\Controllers\Admin;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Support\Actions\DraftSupportRequestAnswer;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SupportRequestDraftsControllerTest extends TestCase
{
    use CreatesUsersWithRoles,
        RefreshDatabase;

    #[Test]
    public function an_admin_asks_for_a_draft_answer_and_gets_it_with_its_usage(): void
    {
        $admin = $this->userWithRole(Role::Admin);
        $supportRequest = SupportRequest::factory()->create();
        $draft = SupportRequestDraft::factory()->for($supportRequest)->for($admin, 'admin')->create();
        DraftSupportRequestAnswer::mock()->shouldReceive('handle')
            ->once()
            ->withArgs(fn (User $asker, SupportRequest $request): bool => $asker->is($admin) && $request->is($supportRequest))
            ->andReturn($draft);

        $this->draft($admin, $supportRequest)
            ->assertCreated()
            ->assertExactJson(['data' => [
                'id' => $draft->id,
                'support_request_id' => $supportRequest->id,
                'text' => 'The final fare uses the real time of the trip. [ADMIN: compare the predicted time and the real time.]',
                'is_complete' => true,
                'model' => 'claude-sonnet-5-5',
                'usage' => ['input_tokens' => 2664, 'output_tokens' => 590],
                'instructions_version' => 'a1b2c3d4',
                'created_at' => $draft->created_at?->toIso8601String(),
            ]]);
    }

    #[Test]
    public function a_draft_answer_that_is_cut_gives_201_and_says_so(): void
    {
        $draft = SupportRequestDraft::factory()->create(['is_complete' => false]);
        DraftSupportRequestAnswer::mock()->shouldReceive('handle')->andReturn($draft);

        $this->draft($this->userWithRole(Role::Admin), $draft->supportRequest)
            ->assertCreated()
            ->assertJsonPath('data.is_complete', false);
    }

    #[Test]
    public function a_guest_is_unauthenticated(): void
    {
        DraftSupportRequestAnswer::mock()->shouldNotReceive('handle');

        $this->postJson(route('admin.support.requests.drafts.store', SupportRequest::factory()->create()))->assertUnauthorized();
    }

    #[Test]
    #[TestWith([Channel::UserApp, Role::Rider])]
    #[TestWith([Channel::DriverApp, Role::Driver])]
    #[TestWith([Channel::AdminPanel, Role::Rider])]
    public function only_an_admin_with_an_admin_panel_token_asks_for_a_draft_answer(Channel $channel, Role $role): void
    {
        DraftSupportRequestAnswer::mock()->shouldNotReceive('handle');

        $this->draft($this->userWithRole($role), SupportRequest::factory()->create(), $channel)->assertForbidden();
    }

    #[Test]
    public function a_support_request_that_does_not_exist_gives_404(): void
    {
        DraftSupportRequestAnswer::mock()->shouldNotReceive('handle');

        $this->withToken($this->tokenFor($this->userWithRole(Role::Admin), Channel::AdminPanel))
            ->postJson(route('admin.support.requests.drafts.store', 999))
            ->assertNotFound();
    }

    #[Test]
    public function an_ai_provider_that_fails_gives_503_without_the_text_of_the_provider(): void
    {
        DraftSupportRequestAnswer::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Rate limit of org-123 exceeded.')));

        $response = $this->draft($this->userWithRole(Role::Admin), SupportRequest::factory()->create())
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'The assistant is unavailable. Try again later.');

        $this->assertStringNotContainsString('org-123', (string) $response->getContent());
    }

    #[Test]
    public function an_ai_provider_that_does_not_answer_in_time_gives_504(): void
    {
        DraftSupportRequestAnswer::mock()->shouldReceive('handle')->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $this->draft($this->userWithRole(Role::Admin), SupportRequest::factory()->create())
            ->assertStatus(504)
            ->assertJsonPath('message', 'The assistant did not answer in time. Try again.');
    }

    #[Test]
    public function the_rate_limit_stops_an_admin_and_not_a_different_admin(): void
    {
        config(['support.drafts.rate_limit_per_hour' => 2]);
        $supportRequest = SupportRequest::factory()->create();
        DraftSupportRequestAnswer::mock()->shouldReceive('handle')->times(3)->andReturn(SupportRequestDraft::factory()->for($supportRequest)->create());
        $admin = $this->userWithRole(Role::Admin);

        $this->draft($admin, $supportRequest)->assertCreated()->assertHeader('X-RateLimit-Remaining', 1);
        $this->draft($admin, $supportRequest)->assertCreated()->assertHeader('X-RateLimit-Remaining', 0);
        $this->draft($admin, $supportRequest)->assertTooManyRequests();

        $this->draft($this->userWithRole(Role::Admin), $supportRequest)->assertCreated();
    }

    /**
     * @return TestResponse<Response>
     */
    private function draft(User $user, SupportRequest $supportRequest, Channel $channel = Channel::AdminPanel): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenFor($user, $channel))
            ->postJson(route('admin.support.requests.drafts.store', $supportRequest));
    }
}
