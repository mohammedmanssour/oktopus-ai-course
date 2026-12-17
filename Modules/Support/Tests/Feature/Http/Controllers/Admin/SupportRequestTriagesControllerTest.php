<?php

namespace Modules\Support\Tests\Feature\Http\Controllers\Admin;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Support\Actions\QueueSupportRequestDraft;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Models\SupportRequestTriage;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SupportRequestTriagesControllerTest extends TestCase
{
    use CreatesUsersWithRoles,
        RefreshDatabase;

    #[Test]
    public function an_admin_asks_for_a_triage_and_gets_it_with_its_usage(): void
    {
        $supportRequest = SupportRequest::factory()->create();
        $triage = SupportRequestTriage::factory()->for($supportRequest)->create();
        TriageSupportRequest::mock()->shouldReceive('handle')
            ->once()
            ->withArgs(fn (SupportRequest $request): bool => $request->is($supportRequest))
            ->andReturn($triage);

        $this->triage($this->userWithRole(Role::Admin), $supportRequest)
            ->assertCreated()
            ->assertExactJson(['data' => [
                'id' => $triage->id,
                'support_request_id' => $supportRequest->id,
                'status' => 'completed',
                'failure_reason' => null,
                'category' => 'fare',
                'priority' => 'normal',
                'language' => 'en',
                'summary' => 'Rider asks why the final fare of 100.90 AED is higher than the estimate of 90.40 AED.',
                'is_safety_report' => false,
                'amounts' => [
                    ['value' => 9040, 'currency' => 'AED', 'label' => 'estimate'],
                    ['value' => 10090, 'currency' => 'AED', 'label' => 'final_fare'],
                ],
                'model' => 'claude-sonnet-5-5',
                'attempts' => 1,
                'usage' => ['input_tokens' => 2335, 'output_tokens' => 146],
                'instructions_version' => 'a1b2c3d4',
                'created_at' => $triage->created_at?->toIso8601String(),
            ]]);
    }

    #[Test]
    public function the_triage_of_a_safety_report_has_the_flag_and_the_priority_urgent(): void
    {
        $triage = SupportRequestTriage::factory()->safetyReport()->create();
        TriageSupportRequest::mock()->shouldReceive('handle')->andReturn($triage);

        $this->triage($this->userWithRole(Role::Admin), $triage->supportRequest)
            ->assertCreated()
            ->assertJsonPath('data.category', 'safety')
            ->assertJsonPath('data.priority', 'urgent')
            ->assertJsonPath('data.is_safety_report', true)
            ->assertJsonPath('data.amounts', []);
    }

    #[Test]
    public function a_triage_that_failed_two_times_gives_201_with_the_status_failed(): void
    {
        $triage = SupportRequestTriage::factory()->failed()->create();
        TriageSupportRequest::mock()->shouldReceive('handle')->andReturn($triage);

        $this->triage($this->userWithRole(Role::Admin), $triage->supportRequest)
            ->assertCreated()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure_reason', 'not_valid')
            ->assertJsonPath('data.priority', null)
            ->assertJsonPath('data.attempts', 2);
    }

    #[Test]
    public function a_guest_is_unauthenticated(): void
    {
        TriageSupportRequest::mock()->shouldNotReceive('handle');

        $this->postJson(route('admin.support.requests.triages.store', SupportRequest::factory()->create()))->assertUnauthorized();
    }

    #[Test]
    #[TestWith([Channel::UserApp, Role::Rider])]
    #[TestWith([Channel::UserApp, Role::Admin])]
    #[TestWith([Channel::DriverApp, Role::Driver])]
    #[TestWith([Channel::AdminPanel, Role::Rider])]
    #[TestWith([Channel::AdminPanel, Role::Driver])]
    public function only_an_admin_with_an_admin_panel_token_asks_for_a_triage(Channel $channel, Role $role): void
    {
        TriageSupportRequest::mock()->shouldNotReceive('handle');

        $this->triage($this->userWithRole($role), SupportRequest::factory()->create(), $channel)->assertForbidden();
    }

    #[Test]
    public function a_support_request_that_does_not_exist_gives_404(): void
    {
        TriageSupportRequest::mock()->shouldNotReceive('handle');

        $this->withToken($this->tokenFor($this->userWithRole(Role::Admin), Channel::AdminPanel))
            ->postJson(route('admin.support.requests.triages.store', 999))
            ->assertNotFound();
    }

    #[Test]
    public function an_ai_provider_that_fails_gives_503_without_the_text_of_the_provider(): void
    {
        TriageSupportRequest::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Rate limit of org-123 exceeded.')));

        $response = $this->triage($this->userWithRole(Role::Admin), SupportRequest::factory()->create())
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'The assistant is unavailable. Try again later.');

        $this->assertStringNotContainsString('org-123', (string) $response->getContent());
    }

    #[Test]
    public function an_ai_provider_that_does_not_answer_in_time_gives_504(): void
    {
        TriageSupportRequest::mock()->shouldReceive('handle')->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $this->triage($this->userWithRole(Role::Admin), SupportRequest::factory()->create())
            ->assertStatus(504)
            ->assertJsonPath('message', 'The assistant did not answer in time. Try again.');
    }

    #[Test]
    public function the_rate_limit_stops_an_admin_and_not_a_different_admin(): void
    {
        config(['support.triage.rate_limit_per_hour' => 2]);
        $supportRequest = SupportRequest::factory()->create();
        TriageSupportRequest::mock()->shouldReceive('handle')->times(3)->andReturn(SupportRequestTriage::factory()->for($supportRequest)->create());
        $admin = $this->userWithRole(Role::Admin);

        $this->triage($admin, $supportRequest)->assertCreated()->assertHeader('X-RateLimit-Remaining', 1);
        $this->triage($admin, $supportRequest)->assertCreated()->assertHeader('X-RateLimit-Remaining', 0);
        $this->triage($admin, $supportRequest)->assertTooManyRequests();

        $this->triage($this->userWithRole(Role::Admin), $supportRequest)->assertCreated();
    }

    #[Test]
    public function the_limit_of_the_triages_is_not_the_limit_of_the_draft_answers(): void
    {
        config(['support.triage.rate_limit_per_hour' => 1, 'support.drafts.rate_limit_per_hour' => 1]);
        $supportRequest = SupportRequest::factory()->create();
        TriageSupportRequest::mock()->shouldReceive('handle')->once()->andReturn(SupportRequestTriage::factory()->for($supportRequest)->create());
        QueueSupportRequestDraft::mock()->shouldReceive('handle')->once()->andReturn(SupportRequestDraft::factory()->pending()->for($supportRequest)->create());
        $admin = $this->userWithRole(Role::Admin);

        $this->triage($admin, $supportRequest)->assertCreated();
        $this->triage($admin, $supportRequest)->assertTooManyRequests();

        $this->app['auth']->forgetGuards();
        $this->withToken($this->tokenFor($admin, Channel::AdminPanel))
            ->postJson(route('admin.support.requests.drafts.store', $supportRequest))
            ->assertAccepted();
    }

    /**
     * @return TestResponse<Response>
     */
    private function triage(User $user, SupportRequest $supportRequest, Channel $channel = Channel::AdminPanel): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenFor($user, $channel))
            ->postJson(route('admin.support.requests.triages.store', $supportRequest));
    }
}
