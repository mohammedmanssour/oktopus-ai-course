<?php

namespace Modules\Support\Tests\Unit\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Billing\Models\Payment;
use Modules\Shared\Support\Money;
use Modules\Support\Tools\LookupTrip;
use Modules\Support\Tools\Results\TripDetail;
use Modules\Trips\Enums\TripCancellationReason;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LookupTripTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function its_name_is_the_name_of_the_class(): void
    {
        $this->assertSame('LookupTrip', ToolNameResolver::resolve(new LookupTrip(User::factory()->make())));
    }

    #[Test]
    public function its_description_says_what_it_reads_and_when_to_call_it(): void
    {
        $description = (new LookupTrip(User::factory()->make()))->description();

        $this->assertStringContainsString('one trip of the user', $description);
        $this->assertStringContainsString('payments', $description);
        $this->assertStringContainsString('the real time from the pickup to the completion', $description);
        $this->assertStringContainsString('Call it when', $description);
    }

    #[Test]
    public function its_schema_has_one_required_integer_the_trip_id(): void
    {
        $schema = (new ObjectSchema((new LookupTrip(User::factory()->make()))->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame(['trip_id'], array_keys($schema['properties']));
        $this->assertSame('integer', $schema['properties']['trip_id']['type']);
        $this->assertSame(['trip_id'], $schema['required']);
    }

    #[Test]
    public function it_returns_the_trip_of_the_user_with_its_times_its_durations_and_its_payments(): void
    {
        $user = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $trip = Trip::factory()->for($user, 'rider')->paid()->create([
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
        $trip->payments()->firstOrFail()->forceFill(['created_at' => '2026-11-28 10:24:28'])->save();

        $result = (new LookupTrip($user))->handle(new Request(['trip_id' => $trip->id]));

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

            Payments: 1, newest first.
            time | amount | status
            2026-11-28 14:24 | 46.07 | succeeded
            TEXT, $result);
    }

    #[Test]
    public function the_result_has_no_coordinates_no_city_no_driver_and_no_reference_of_the_payment_provider(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $payment = $trip->payments()->firstOrFail();

        $result = (new LookupTrip($user))->handle(new Request(['trip_id' => $trip->id]));

        $this->assertStringNotContainsString((string) $trip->pickup->latitude, $result);
        $this->assertStringNotContainsString((string) $trip->dropoff->longitude, $result);
        $this->assertStringNotContainsString($trip->city->name.',', $result);
        $this->assertStringNotContainsString((string) $trip->driver?->name, $result);
        $this->assertStringNotContainsString((string) $payment->provider_reference_id, $result);
    }

    #[Test]
    public function a_trip_with_many_payments_gives_the_newest_and_says_how_many_it_has_below_the_maximum_size(): void
    {
        $user = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $trip = Trip::factory()->for($user, 'rider')->enRoute()->cancelled()->create([
            'id' => 9_000_000,
            'estimate' => Money::fromInt(999_999, new Currency('AED')),
            'cancellation_reason' => TripCancellationReason::NoDriverAccepted,
        ]);
        Payment::factory()->failed()->count(TripDetail::MaxPayments + 4)->create(['trip_id' => $trip->id, 'amount' => Money::fromInt(999_999, new Currency('AED'))]);

        $result = (new LookupTrip($user))->handle(new Request(['trip_id' => $trip->id]));

        $this->assertStringContainsString("\nPayments: 14. The 10 newest are below.\n", $result);
        $this->assertSame(TripDetail::MaxPayments, substr_count($result, '| failed'));
        $this->assertLessThan(LookupTrip::MaxResultCharacters, mb_strlen($result), 'The largest result has '.mb_strlen($result).' characters.');
    }

    #[Test]
    public function a_trip_of_another_user_gives_a_sentence_and_not_the_trip(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->paid()->create();

        $result = (new LookupTrip($user))->handle(new Request(['trip_id' => $trip->id]));

        $this->assertSame("No trip with the id {$trip->id} belongs to this user.", $result);
    }

    #[Test]
    public function a_user_who_is_a_driver_and_a_rider_reads_only_the_trips_they_requested(): void
    {
        $user = User::factory()->create();
        $driven = Trip::factory()->paid()->create(['driver_id' => $user->id]);

        $result = (new LookupTrip($user))->handle(new Request(['trip_id' => $driven->id]));

        $this->assertSame("No trip with the id {$driven->id} belongs to this user.", $result);
    }

    #[Test]
    public function a_trip_that_does_not_exist_gives_the_same_sentence(): void
    {
        $result = (new LookupTrip(User::factory()->create()))->handle(new Request(['trip_id' => 999999]));

        $this->assertSame('No trip with the id 999999 belongs to this user.', $result);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[Test]
    #[DataProvider('invalidArgumentsProvider')]
    public function a_trip_id_that_is_missing_not_a_number_or_below_one_is_refused_before_any_query(array $arguments, string $message): void
    {
        try {
            (new LookupTrip(User::factory()->create()))->handle(new Request($arguments));
            $this->fail('The tool did not throw.');
        } catch (ValidationException $exception) {
            $this->assertSame([$message], $exception->validator->errors()->all());
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidArgumentsProvider(): array
    {
        return [
            'No trip id' => [[], 'The trip id field is required.'],
            'A trip id that is text' => [['trip_id' => 'the airport trip'], 'The trip id field must be an integer.'],
            'A trip id of zero' => [['trip_id' => 0], 'The trip id field must be at least 1.'],
        ];
    }
}
