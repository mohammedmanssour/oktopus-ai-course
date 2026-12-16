<?php

namespace Modules\Support\Tests\Unit\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Support\Tools\LookupTrip;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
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
    public function it_returns_the_trip_of_the_user_as_the_api_shows_it_with_its_payments(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();

        $result = (new LookupTrip($user))->handle(new Request(['trip_id' => $trip->id]));

        $data = json_decode($result, true)['data'];
        $this->assertSame($trip->id, $data['id']);
        $this->assertSame('completed', $data['status']);
        $this->assertSame($trip->final_fare?->toDecimal(), (float) $data['final_fare']['decimal']);
        $this->assertCount(1, $data['payments']['data']);
        $this->assertSame($trip->final_fare?->toDecimal(), (float) $data['payments']['data'][0]['amount']['decimal']);
        $this->assertSame(
            fractal()->item($trip->fresh(['city', 'payments']))->transformWith(Trip::transformer())->parseIncludes('payments')->toJson(),
            $result,
        );
    }

    #[Test]
    public function the_result_has_no_field_that_the_api_hides_from_the_rider(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();

        $data = json_decode((new LookupTrip($user))->handle(new Request(['trip_id' => $trip->id])), true)['data'];

        $this->assertArrayNotHasKey('rider_id', $data);
        $this->assertArrayNotHasKey('driver', $data);
        $this->assertArrayNotHasKey('provider_reference_id', $data['payments']['data'][0]);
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
