<?php

namespace Modules\Support\Tests\Unit\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Shared\Support\Money;
use Modules\Support\Tools\LookupDrivenTrip;
use Modules\Trips\Enums\TripCancellationReason;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LookupDrivenTripTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function its_name_is_the_name_of_the_class_and_its_schema_has_one_required_trip_id(): void
    {
        $tool = new LookupDrivenTrip(User::factory()->make());
        $schema = (new ObjectSchema($tool->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame('LookupDrivenTrip', ToolNameResolver::resolve($tool));
        $this->assertStringContainsString('one trip that the user drove', $tool->description());
        $this->assertStringContainsString('It has no data of the rider', $tool->description());
        $this->assertSame(['trip_id'], $schema['required']);
    }

    #[Test]
    public function it_returns_the_trip_that_the_user_drove_without_the_payments_and_without_the_rider(): void
    {
        $driver = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $rider = User::factory()->create(['name' => 'Layla Hassan']);
        $trip = Trip::factory()->for($rider, 'rider')->paid()->create([
            'driver_id' => $driver->id,
            'created_at' => '2026-11-28 09:56:15',
            'matched_at' => '2026-11-28 09:57:06',
            'departed_at' => '2026-11-28 09:58:05',
            'picked_up_at' => '2026-11-28 10:07:37',
            'completed_at' => '2026-11-28 10:24:27',
            'distance_metres' => 15825,
            'predicted_seconds' => 879,
            'estimate' => Money::fromInt(4498, new Currency('AED')),
            'final_fare' => Money::fromInt(4607, new Currency('AED')),
        ]);

        $result = (new LookupDrivenTrip($driver))->handle(new Request(['trip_id' => $trip->id]));

        $this->assertSame(<<<TEXT
            Trip {$trip->id}. Status: completed.
            Amounts are in AED. Times are in the time zone of the user: Asia/Dubai.
            Requested: 2026-11-28 13:56.
            Accepted by a driver: 2026-11-28 13:57.
            Driver left for the pickup: 2026-11-28 13:58.
            Picked up: 2026-11-28 14:07.
            Completed: 2026-11-28 14:24.
            Distance of the route at the request: 15.8 km.
            Predicted time: 14 min 39 s.
            Real time from the pickup to the completion: 16 min 50 s.
            Estimate: 44.98.
            Final fare: 46.07, fully paid.
            TEXT, $result);
        $this->assertStringNotContainsString('Layla', $result);
        $this->assertStringNotContainsString('Payments', $result);
    }

    #[Test]
    public function a_trip_that_the_user_requested_as_a_rider_gives_a_sentence_and_not_the_trip(): void
    {
        $user = User::factory()->create();
        $requested = Trip::factory()->for($user, 'rider')->paid()->create();

        $result = (new LookupDrivenTrip($user))->handle(new Request(['trip_id' => $requested->id]));

        $this->assertSame("No trip with the id {$requested->id} was driven by this user.", $result);
    }

    #[Test]
    public function the_trip_of_a_different_driver_and_a_missing_trip_give_the_same_sentence(): void
    {
        $driver = User::factory()->create();
        $other = Trip::factory()->paid()->create(['driver_id' => User::factory()->create()->id]);

        $this->assertSame("No trip with the id {$other->id} was driven by this user.", (new LookupDrivenTrip($driver))->handle(new Request(['trip_id' => $other->id])));
        $this->assertSame('No trip with the id 999999 was driven by this user.', (new LookupDrivenTrip($driver))->handle(new Request(['trip_id' => 999999])));
    }

    #[Test]
    public function the_largest_result_is_below_the_maximum_size(): void
    {
        $driver = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $trip = Trip::factory()->enRoute()->cancelled()->create([
            'id' => 9_000_000,
            'driver_id' => $driver->id,
            'estimate' => Money::fromInt(999_999, new Currency('AED')),
            'estimate_is_approximate' => true,
            'predicted_seconds' => null,
            'cancellation_reason' => TripCancellationReason::DriverCancelled,
        ]);

        $result = (new LookupDrivenTrip($driver))->handle(new Request(['trip_id' => $trip->id]));

        $this->assertStringContainsString('Cancellation reason: driver_cancelled.', $result);
        $this->assertLessThan(LookupDrivenTrip::MaxResultCharacters, mb_strlen($result), 'The largest result has '.mb_strlen($result).' characters.');
    }

    #[Test]
    public function a_trip_id_that_is_not_a_positive_integer_is_refused(): void
    {
        try {
            (new LookupDrivenTrip(User::factory()->create()))->handle(new Request(['trip_id' => 0]));
            $this->fail('The tool did not throw.');
        } catch (ValidationException $exception) {
            $this->assertSame(['The trip id field must be at least 1.'], $exception->validator->errors()->all());
        }
    }
}
