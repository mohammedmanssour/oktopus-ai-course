<?php

namespace Modules\Support\Tests\Feature\Http\Controllers\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Jobs\BroadcastAgent;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Actions\QueueSupportRequestDraft;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Enums\DraftFailureReason;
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
    public function an_admin_asks_for_a_draft_answer_and_gets_202_with_a_pending_draft(): void
    {
        $admin = $this->userWithRole(Role::Admin);
        $supportRequest = SupportRequest::factory()->create();
        $draft = SupportRequestDraft::factory()->pending()->for($supportRequest)->for($admin, 'admin')->create();
        QueueSupportRequestDraft::mock()->shouldReceive('handle')
            ->once()
            ->withArgs(fn (User $asker, SupportRequest $request): bool => $asker->is($admin) && $request->is($supportRequest))
            ->andReturn($draft);

        $this->draft($admin, $supportRequest)
            ->assertAccepted()
            ->assertExactJson(['data' => [
                'id' => $draft->id,
                'support_request_id' => $supportRequest->id,
                'status' => 'pending',
                'failure_reason' => null,
                'invocation_id' => '019b2a6e-7c1d-7e55-9d0a-3f1c5a8e2b40',
                'text' => null,
                'is_complete' => null,
                'model' => null,
                'usage' => ['input_tokens' => null, 'output_tokens' => null],
                'instructions_version' => 'a1b2c3d4',
                'created_at' => $draft->created_at?->toIso8601String(),
            ]]);
    }

    #[Test]
    public function the_request_puts_the_run_on_the_queue_and_makes_no_request_to_the_model(): void
    {
        Queue::fake();
        SupportAgent::fake();
        $supportRequest = SupportRequest::factory()->create();

        $this->draft($this->userWithRole(Role::Admin), $supportRequest)
            ->assertAccepted()
            ->assertJsonPath('data.status', 'pending');

        Queue::assertPushedOn(AiQueue::Queue, BroadcastAgent::class);
        SupportAgent::assertNeverPrompted();
    }

    #[Test]
    public function an_admin_reads_a_completed_draft_with_its_text_and_usage(): void
    {
        $draft = SupportRequestDraft::factory()->create(['invocation_id' => '019b2a6e-7c1d-7e55-9d0a-3f1c5a8e2b40']);

        $this->show($this->userWithRole(Role::Admin), $draft)
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $draft->id,
                'support_request_id' => $draft->support_request_id,
                'status' => 'completed',
                'failure_reason' => null,
                'invocation_id' => '019b2a6e-7c1d-7e55-9d0a-3f1c5a8e2b40',
                'text' => 'The final fare uses the real time of the trip. [ADMIN: compare the predicted time and the real time.]',
                'is_complete' => true,
                'model' => 'claude-sonnet-5-5',
                'usage' => ['input_tokens' => 2664, 'output_tokens' => 590],
                'instructions_version' => 'a1b2c3d4',
                'created_at' => $draft->created_at?->toIso8601String(),
            ]]);
    }

    #[Test]
    public function a_failed_draft_shows_its_reason_and_no_text(): void
    {
        $draft = SupportRequestDraft::factory()->failed(DraftFailureReason::WorkerStopped)->create();

        $this->show($this->userWithRole(Role::Admin), $draft)
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure_reason', 'worker_stopped')
            ->assertJsonPath('data.text', null);
    }

    #[Test]
    public function an_admin_reads_the_draft_that_a_different_admin_asked_for(): void
    {
        $draft = SupportRequestDraft::factory()->for($this->userWithRole(Role::Admin), 'admin')->create();

        $this->show($this->userWithRole(Role::Admin), $draft)->assertOk()->assertJsonPath('data.id', $draft->id);
    }

    #[Test]
    public function a_draft_of_a_different_support_request_gives_404(): void
    {
        $draft = SupportRequestDraft::factory()->create();

        $this->withToken($this->tokenFor($this->userWithRole(Role::Admin), Channel::AdminPanel))
            ->getJson(route('admin.support.requests.drafts.show', [SupportRequest::factory()->create(), $draft]))
            ->assertNotFound();
    }

    #[Test]
    #[TestWith([Channel::UserApp, Role::Rider])]
    #[TestWith([Channel::DriverApp, Role::Driver])]
    #[TestWith([Channel::AdminPanel, Role::Rider])]
    public function only_an_admin_with_an_admin_panel_token_reads_a_draft_answer(Channel $channel, Role $role): void
    {
        $this->show($this->userWithRole($role), SupportRequestDraft::factory()->create(), $channel)->assertForbidden();
    }

    #[Test]
    public function reading_a_draft_does_not_use_the_rate_limit_of_the_draft_answers(): void
    {
        config(['support.drafts.rate_limit_per_hour' => 1]);
        $admin = $this->userWithRole(Role::Admin);
        $draft = SupportRequestDraft::factory()->pending()->create();

        $this->show($admin, $draft)->assertOk()->assertHeaderMissing('X-RateLimit-Remaining');
        $this->show($admin, $draft)->assertOk();
        $this->show($admin, $draft)->assertOk();
    }

    #[Test]
    public function a_guest_is_unauthenticated(): void
    {
        QueueSupportRequestDraft::mock()->shouldNotReceive('handle');

        $this->postJson(route('admin.support.requests.drafts.store', SupportRequest::factory()->create()))->assertUnauthorized();
    }

    #[Test]
    #[TestWith([Channel::UserApp, Role::Rider])]
    #[TestWith([Channel::DriverApp, Role::Driver])]
    #[TestWith([Channel::AdminPanel, Role::Rider])]
    public function only_an_admin_with_an_admin_panel_token_asks_for_a_draft_answer(Channel $channel, Role $role): void
    {
        QueueSupportRequestDraft::mock()->shouldNotReceive('handle');

        $this->draft($this->userWithRole($role), SupportRequest::factory()->create(), $channel)->assertForbidden();
    }

    #[Test]
    public function a_support_request_that_does_not_exist_gives_404(): void
    {
        QueueSupportRequestDraft::mock()->shouldNotReceive('handle');

        $this->withToken($this->tokenFor($this->userWithRole(Role::Admin), Channel::AdminPanel))
            ->postJson(route('admin.support.requests.drafts.store', 999))
            ->assertNotFound();
    }

    #[Test]
    public function the_rate_limit_stops_an_admin_and_not_a_different_admin(): void
    {
        config(['support.drafts.rate_limit_per_hour' => 2]);
        $supportRequest = SupportRequest::factory()->create();
        QueueSupportRequestDraft::mock()->shouldReceive('handle')->times(3)->andReturn(SupportRequestDraft::factory()->pending()->for($supportRequest)->create());
        $admin = $this->userWithRole(Role::Admin);

        $this->draft($admin, $supportRequest)->assertAccepted()->assertHeader('X-RateLimit-Remaining', 1);
        $this->draft($admin, $supportRequest)->assertAccepted()->assertHeader('X-RateLimit-Remaining', 0);
        $this->draft($admin, $supportRequest)->assertTooManyRequests();

        $this->draft($this->userWithRole(Role::Admin), $supportRequest)->assertAccepted();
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

    /**
     * @return TestResponse<Response>
     */
    private function show(User $user, SupportRequestDraft $draft, Channel $channel = Channel::AdminPanel): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenFor($user, $channel))
            ->getJson(route('admin.support.requests.drafts.show', [$draft->support_request_id, $draft]));
    }
}
