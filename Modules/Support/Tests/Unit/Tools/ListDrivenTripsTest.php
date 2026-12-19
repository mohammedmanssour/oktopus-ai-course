<?php

namespace Modules\Support\Tests\Unit\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Shared\Support\Money;
use Modules\Support\Tests\Support\ReadsToolResults;
use Modules\Support\Tools\ListDrivenTrips;
use Modules\Support\Tools\ListTrips;
use Modules\Support\Tools\Results\TripList;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ListDrivenTrips shares its arguments, its validation, and its table with ListTrips (ListsTrips), and ListTripsTest
 * tests them. This test holds what is different: the start of the query, the role, and the data of the rider.
 */
class ListDrivenTripsTest extends TestCase
{
    use ReadsToolResults,
        RefreshDatabase;

    #[Test]
    public function its_name_is_the_name_of_the_class_and_its_description_names_the_role_and_the_next_tool(): void
    {
        $tool = new ListDrivenTrips(User::factory()->make());

        $this->assertSame('ListDrivenTrips', ToolNameResolver::resolve($tool));
        $this->assertStringContainsString('trips that the user drove as a driver', $tool->description());
        $this->assertStringContainsString('Then call LookupDrivenTrip', $tool->description());
    }

    #[Test]
    public function its_schema_is_the_schema_of_list_trips(): void
    {
        $user = User::factory()->make();

        $this->assertSame(
            (new ObjectSchema((new ListTrips($user))->schema(new JsonSchemaTypeFactory)))->toSchema(),
            (new ObjectSchema((new ListDrivenTrips($user))->schema(new JsonSchemaTypeFactory)))->toSchema(),
        );
    }

    #[Test]
    public function a_user_who_rides_and_drives_gets_only_the_trips_that_they_drove(): void
    {
        $user = User::factory()->create();
        $driven = Trip::factory()->paid()->create(['driver_id' => $user->id, 'final_fare' => Money::fromInt(4421, new Currency('AED'))]);
        $requested = Trip::factory()->for($user, 'rider')->paid()->create(['final_fare' => Money::fromInt(4598, new Currency('AED'))]);
        $otherDrivers = Trip::factory()->paid()->create();

        $result = (new ListDrivenTrips($user))->handle(new Request(['limit' => 20]));

        $this->assertSame([(string) $driven->id], $this->column($result, TripList::Columns, 'id'));
        $this->assertStringContainsString('Completed trips that match: 1. Their final fares add up to 44.21 AED.', $result);
        $this->assertStringNotContainsString('45.98', $result);
        $this->assertNotContains((string) $requested->id, $this->column($result, TripList::Columns, 'id'));
        $this->assertNotContains((string) $otherDrivers->id, $this->column($result, TripList::Columns, 'id'));
    }

    #[Test]
    public function the_rows_have_no_data_of_the_rider(): void
    {
        $driver = User::factory()->create();
        $rider = User::factory()->create(['name' => 'Layla Hassan', 'email' => 'layla@example.com']);
        Trip::factory()->for($rider, 'rider')->paid()->create(['driver_id' => $driver->id]);

        $result = (new ListDrivenTrips($driver))->handle(new Request([]));

        $this->assertStringNotContainsString('Layla', $result);
        $this->assertStringNotContainsString('layla@example.com', $result);
        $this->assertStringNotContainsString((string) $rider->id.' |', $result);
    }

    #[Test]
    public function no_trip_that_matches_names_the_trips_of_the_role(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->create();

        $result = (new ListDrivenTrips($user))->handle(new Request([]));

        $this->assertSame('The user has no trip that matches. Filter: none, each trip that the user drove.', $result);
    }

    #[Test]
    public function the_largest_page_is_below_the_maximum_size_of_a_result(): void
    {
        $driver = User::factory()->create();
        Trip::factory()->count(ListDrivenTrips::MaxLimit)->paid()->create([
            'driver_id' => $driver->id,
            'estimate' => Money::fromInt(999_999, new Currency('AED')),
            'final_fare' => Money::fromInt(999_999, new Currency('AED')),
        ]);

        $result = (new ListDrivenTrips($driver))->handle(new Request(['limit' => ListDrivenTrips::MaxLimit]));

        $this->assertCount(ListDrivenTrips::MaxLimit, $this->rows($result, TripList::Columns));
        $this->assertLessThan(ListDrivenTrips::MaxResultCharacters, mb_strlen($result), 'The largest result has '.mb_strlen($result).' characters.');
    }

    #[Test]
    public function an_argument_that_is_not_valid_is_refused_as_in_list_trips(): void
    {
        try {
            (new ListDrivenTrips(User::factory()->create()))->handle(new Request(['limit' => 21]));
            $this->fail('The tool did not throw.');
        } catch (ValidationException $exception) {
            $this->assertSame(['The limit field must be between 1 and 20.'], $exception->validator->errors()->all());
        }
    }
}
