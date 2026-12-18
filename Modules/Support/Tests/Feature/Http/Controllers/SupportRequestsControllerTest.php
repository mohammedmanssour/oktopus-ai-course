<?php

namespace Modules\Support\Tests\Feature\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Events\SupportRequestCreated;
use Modules\Support\Models\SupportRequest;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SupportRequestsControllerTest extends TestCase
{
    use CreatesUsersWithRoles,
        RefreshDatabase;

    private const string Body = 'The driver went through a red light on Sheikh Zayed Road.';

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SupportRequestCreated::class]);
    }

    #[Test]
    public function a_rider_sends_a_support_request_and_gets_what_oktopus_stored_without_a_triage(): void
    {
        $rider = User::factory()->create();

        $response = $this->send($rider)->assertCreated();

        $supportRequest = SupportRequest::query()->sole();
        $response->assertExactJson(['data' => [
            'id' => $supportRequest->id,
            'trip_id' => null,
            'body' => self::Body,
            'created_at' => $supportRequest->created_at?->toIso8601String(),
        ]]);
        $this->assertSame([$rider->id, Channel::UserApp], [$supportRequest->user_id, $supportRequest->channel]);
    }

    #[Test]
    public function the_request_dispatches_the_event_and_makes_no_request_to_the_model(): void
    {
        SupportRequestTriageAgent::fake();

        $this->send(User::factory()->create())->assertCreated();

        Event::assertDispatched(SupportRequestCreated::class, fn (SupportRequestCreated $event): bool => $event->supportRequest->is(SupportRequest::query()->sole()));
        SupportRequestTriageAgent::assertNeverPrompted();
    }

    #[Test]
    public function a_driver_sends_a_support_request_from_the_driver_app_with_a_trip_that_the_driver_drove(): void
    {
        $driver = $this->userWithRole(Role::Driver);
        $trip = Trip::factory()->for($driver, 'driver')->create();

        $this->send($driver, Channel::DriverApp, ['trip_id' => $trip->id])
            ->assertCreated()
            ->assertJsonPath('data.trip_id', $trip->id);

        $this->assertSame(Channel::DriverApp, SupportRequest::query()->sole()->channel);
    }

    #[Test]
    public function the_channel_and_the_writer_come_from_the_credential_and_not_from_the_body(): void
    {
        $rider = User::factory()->create();
        $other = User::factory()->create();

        $this->send($rider, Channel::UserApp, ['channel' => 'driver-app', 'user_id' => $other->id])->assertCreated();

        $supportRequest = SupportRequest::query()->sole();
        $this->assertSame([$rider->id, Channel::UserApp], [$supportRequest->user_id, $supportRequest->channel]);
    }

    #[Test]
    public function a_trip_of_another_user_gives_404_and_stores_nothing(): void
    {
        $trip = Trip::factory()->create();

        $this->send(User::factory()->create(), Channel::UserApp, ['trip_id' => $trip->id])->assertNotFound();

        $this->assertSame(0, SupportRequest::query()->count());
        Event::assertNotDispatched(SupportRequestCreated::class);
    }

    #[Test]
    public function a_text_above_the_limit_gives_422(): void
    {
        $this->send(User::factory()->create(), Channel::UserApp, ['body' => str_repeat('a', SupportRequest::MaxBodyLength + 1)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['body']);

        Event::assertNotDispatched(SupportRequestCreated::class);
    }

    #[Test]
    #[TestWith([Channel::DriverApp, 'support.requests.store'])]
    #[TestWith([Channel::AdminPanel, 'support.requests.store'])]
    #[TestWith([Channel::UserApp, 'driver.support.requests.store'])]
    #[TestWith([Channel::AdminPanel, 'driver.support.requests.store'])]
    public function each_route_refuses_a_credential_of_a_different_app(Channel $channel, string $route): void
    {
        $user = $this->userWithRole(Role::Driver);

        $this->withToken($this->tokenFor($user, $channel))
            ->postJson(route($route), ['body' => self::Body])
            ->assertForbidden();

        $this->assertSame(0, SupportRequest::query()->count());
    }

    #[Test]
    public function a_rider_without_the_driver_role_cannot_use_the_route_of_the_driver_app(): void
    {
        $this->send(User::factory()->create(), Channel::DriverApp)->assertForbidden();
    }

    #[Test]
    public function a_guest_sends_no_support_request(): void
    {
        $this->postJson(route('support.requests.store'), ['body' => self::Body])->assertUnauthorized();
        $this->postJson(route('driver.support.requests.store'), ['body' => self::Body])->assertUnauthorized();
    }

    #[Test]
    public function the_rate_limit_stops_a_user_in_the_two_apps_together_and_not_a_different_user(): void
    {
        config(['support.requests.rate_limit_per_hour' => 2]);
        $driver = $this->userWithRole(Role::Driver);

        $this->send($driver)->assertCreated()->assertHeader('X-RateLimit-Remaining', 1);
        $this->send($driver, Channel::DriverApp)->assertCreated()->assertHeader('X-RateLimit-Remaining', 0);
        $this->send($driver)->assertTooManyRequests();
        $this->send($driver, Channel::DriverApp)->assertTooManyRequests();

        $this->send(User::factory()->create())->assertCreated();
        $this->assertSame(3, SupportRequest::query()->count());
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function send(User $user, Channel $channel = Channel::UserApp, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenFor($user, $channel))
            ->postJson(route($channel === Channel::DriverApp ? 'driver.support.requests.store' : 'support.requests.store'), ['body' => self::Body, ...$body]);
    }
}
