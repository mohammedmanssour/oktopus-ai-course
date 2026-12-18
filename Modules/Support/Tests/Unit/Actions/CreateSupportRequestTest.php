<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use LogicException;
use Modules\Support\Actions\CreateSupportRequest;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Data\SupportRequestData;
use Modules\Support\Events\SupportRequestCreated;
use Modules\Support\Models\SupportRequest;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CreateSupportRequestTest extends TestCase
{
    use RefreshDatabase;

    private const string Body = 'The driver went through a red light on Sheikh Zayed Road.';

    #[Test]
    public function it_stores_the_support_request_of_a_rider_with_the_writer_and_the_channel(): void
    {
        $rider = User::factory()->create();

        $supportRequest = CreateSupportRequest::make()->handle($rider, Channel::UserApp, $this->data());

        $this->assertSame(1, SupportRequest::query()->count());
        $this->assertSame([
            'user_id' => $rider->id,
            'channel' => Channel::UserApp,
            'trip_id' => null,
            'body' => self::Body,
        ], $supportRequest->fresh()?->only(['user_id', 'channel', 'trip_id', 'body']));
    }

    #[Test]
    public function a_rider_attaches_a_trip_that_the_rider_requested(): void
    {
        $rider = User::factory()->create();
        $trip = Trip::factory()->for($rider, 'rider')->create();

        $supportRequest = CreateSupportRequest::make()->handle($rider, Channel::UserApp, $this->data($trip->id));

        $this->assertSame($trip->id, $supportRequest->trip_id);
    }

    #[Test]
    public function a_driver_attaches_a_trip_that_the_driver_drove(): void
    {
        $driver = User::factory()->create();
        $trip = Trip::factory()->for($driver, 'driver')->create();

        $supportRequest = CreateSupportRequest::make()->handle($driver, Channel::DriverApp, $this->data($trip->id));

        $this->assertSame($trip->id, $supportRequest->trip_id);
        $this->assertSame(Channel::DriverApp, $supportRequest->channel);
    }

    #[Test]
    public function a_trip_of_another_user_and_a_missing_trip_store_nothing(): void
    {
        $writer = User::factory()->create();
        $trip = Trip::factory()->create();

        foreach ([$trip->id, $trip->id + 1000] as $tripId) {
            try {
                CreateSupportRequest::make()->handle($writer, Channel::UserApp, $this->data($tripId));
                $this->fail('The action did not throw.');
            } catch (ModelNotFoundException) {
                $this->assertSame(0, SupportRequest::query()->count());
            }
        }
    }

    #[Test]
    public function in_the_user_app_a_driver_cannot_attach_a_trip_that_the_driver_drove(): void
    {
        $driver = User::factory()->create();
        $trip = Trip::factory()->for($driver, 'driver')->create();

        $this->expectException(ModelNotFoundException::class);

        CreateSupportRequest::make()->handle($driver, Channel::UserApp, $this->data($trip->id));
    }

    #[Test]
    public function in_the_driver_app_a_driver_cannot_attach_a_trip_that_the_driver_requested_as_a_rider(): void
    {
        $driver = User::factory()->create();
        $trip = Trip::factory()->for($driver, 'rider')->create();

        $this->expectException(ModelNotFoundException::class);

        CreateSupportRequest::make()->handle($driver, Channel::DriverApp, $this->data($trip->id));
    }

    #[Test]
    public function the_admin_panel_sends_no_support_request(): void
    {
        $this->expectException(LogicException::class);

        CreateSupportRequest::make()->handle(User::factory()->create(), Channel::AdminPanel, $this->data());
    }

    #[Test]
    public function it_makes_no_request_to_the_model_and_dispatches_no_event(): void
    {
        Event::fake([SupportRequestCreated::class]);
        SupportRequestTriageAgent::fake();

        CreateSupportRequest::make()->handle(User::factory()->create(), Channel::UserApp, $this->data());

        SupportRequestTriageAgent::assertNeverPrompted();
        Event::assertNotDispatched(SupportRequestCreated::class);
    }

    private function data(?int $tripId = null): SupportRequestData
    {
        return SupportRequestData::fromArray(['body' => self::Body, 'trip_id' => $tripId]);
    }
}
