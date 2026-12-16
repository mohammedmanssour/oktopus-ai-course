<?php

namespace Modules\Support\Tests\Unit\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Support\Tools\ListTrips;
use Modules\Trips\Enums\TripStatus;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ListTripsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function its_name_is_the_name_of_the_class(): void
    {
        $this->assertSame('ListTrips', ToolNameResolver::resolve(new ListTrips(User::factory()->make())));
    }

    #[Test]
    public function its_description_says_what_it_lists_when_to_call_it_and_which_tool_comes_next(): void
    {
        $description = (new ListTrips(User::factory()->make()))->description();

        $this->assertStringContainsString('trips of the user, newest first', $description);
        $this->assertStringContainsString('names no trip id', $description);
        $this->assertStringContainsString('Then call LookupTrip', $description);
        $this->assertStringContainsString('The list has pages', $description);
    }

    #[Test]
    public function its_schema_names_each_trip_status_the_bound_of_the_limit_and_the_page(): void
    {
        $schema = (new ObjectSchema((new ListTrips(User::factory()->make()))->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame(['status', 'limit', 'page'], array_keys($schema['properties']));
        $this->assertSame('string', $schema['properties']['status']['type']);
        $this->assertSame(array_column(TripStatus::cases(), 'value'), $schema['properties']['status']['enum']);
        $this->assertSame('integer', $schema['properties']['limit']['type']);
        $this->assertSame(1, $schema['properties']['limit']['minimum']);
        $this->assertSame(ListTrips::MaxLimit, $schema['properties']['limit']['maximum']);
        $this->assertSame('integer', $schema['properties']['page']['type']);
        $this->assertSame(1, $schema['properties']['page']['minimum']);
        $this->assertArrayNotHasKey('required', $schema);
    }

    #[Test]
    public function without_arguments_it_returns_the_five_newest_trips_of_the_user_newest_first_without_payments(): void
    {
        $user = User::factory()->create();
        $trips = Trip::factory()->for($user, 'rider')->paid()->count(6)->create();

        $data = json_decode((new ListTrips($user))->handle(new Request), true)['data'];

        $this->assertCount(ListTrips::DefaultLimit, $data);
        $this->assertSame($trips->sortByDesc('id')->take(5)->pluck('id')->values()->all(), array_column($data, 'id'));
        $this->assertSame('completed', $data[0]['status']);
        $this->assertSame($trips->last()->final_fare?->toDecimal(), (float) $data[0]['final_fare']['decimal']);
        $this->assertArrayNotHasKey('payments', $data[0]);
        $this->assertArrayNotHasKey('rider_id', $data[0]);
    }

    #[Test]
    public function the_result_is_the_json_of_the_transformer_for_the_list(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->count(2)->create();

        $result = (new ListTrips($user))->handle(new Request(['limit' => 2]));

        $this->assertSame(
            fractal()->collection($user->trips()->with('city')->latest('id')->limit(2)->get())->transformWith(Trip::transformer())->toJson(),
            $result,
        );
    }

    #[Test]
    public function a_status_returns_only_the_trips_at_that_status(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->count(2)->create();
        $cancelled = Trip::factory()->for($user, 'rider')->cancelled()->create();

        $data = json_decode((new ListTrips($user))->handle(new Request(['status' => 'cancelled'])), true)['data'];

        $this->assertSame([$cancelled->id], array_column($data, 'id'));
        $this->assertSame('cancelled', $data[0]['status']);
    }

    #[Test]
    public function a_limit_bounds_the_result(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->count(3)->create();

        $data = json_decode((new ListTrips($user))->handle(new Request(['limit' => 2])), true)['data'];

        $this->assertCount(2, $data);
    }

    #[Test]
    public function a_page_returns_the_trips_after_the_trips_of_the_pages_before_it(): void
    {
        $user = User::factory()->create();
        $trips = Trip::factory()->for($user, 'rider')->paid()->count(5)->create()->sortByDesc('id')->pluck('id')->values();

        $first = json_decode((new ListTrips($user))->handle(new Request(['limit' => 2])), true)['data'];
        $second = json_decode((new ListTrips($user))->handle(new Request(['limit' => 2, 'page' => 2])), true)['data'];
        $third = json_decode((new ListTrips($user))->handle(new Request(['limit' => 2, 'page' => 3])), true)['data'];

        $this->assertSame($trips->slice(0, 2)->values()->all(), array_column($first, 'id'));
        $this->assertSame($trips->slice(2, 2)->values()->all(), array_column($second, 'id'));
        $this->assertSame($trips->slice(4, 1)->values()->all(), array_column($third, 'id'));
    }

    #[Test]
    public function a_page_after_the_last_trip_gives_the_sentence(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->count(2)->create();

        $this->assertSame('The user has no trip that matches.', (new ListTrips($user))->handle(new Request(['limit' => 2, 'page' => 2])));
    }

    #[Test]
    public function it_returns_only_the_trips_of_the_user(): void
    {
        $user = User::factory()->create();
        $own = Trip::factory()->for($user, 'rider')->paid()->create();
        Trip::factory()->paid()->count(3)->create();

        $data = json_decode((new ListTrips($user))->handle(new Request(['limit' => 20])), true)['data'];

        $this->assertSame([$own->id], array_column($data, 'id'));
    }

    #[Test]
    public function a_user_who_is_a_driver_and_a_rider_sees_only_the_trips_they_requested(): void
    {
        $user = User::factory()->create();
        $requested = Trip::factory()->for($user, 'rider')->paid()->create();
        Trip::factory()->paid()->count(2)->create(['driver_id' => $user->id]);

        $data = json_decode((new ListTrips($user))->handle(new Request(['limit' => 20])), true)['data'];

        $this->assertSame([$requested->id], array_column($data, 'id'));
    }

    #[Test]
    public function no_trip_that_matches_gives_a_sentence_and_not_an_empty_list(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->create();

        $this->assertSame('The user has no trip that matches.', (new ListTrips($user))->handle(new Request(['status' => 'cancelled'])));
        $this->assertSame('The user has no trip that matches.', (new ListTrips(User::factory()->create()))->handle(new Request));
    }

    #[Test]
    public function a_status_that_is_not_a_trip_status_is_refused_with_a_message_that_names_the_statuses(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->cancelled()->create();

        try {
            (new ListTrips($user))->handle(new Request(['status' => 'canceled']));
            $this->fail('The tool did not throw.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['The status must be one of: requested, matched, en_route, in_progress, completed, cancelled.'],
                $exception->validator->errors()->all(),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[Test]
    #[DataProvider('invalidLimitProvider')]
    public function a_limit_or_a_page_outside_the_bound_or_not_a_number_is_refused(array $arguments, string $message): void
    {
        try {
            (new ListTrips(User::factory()->create()))->handle(new Request($arguments));
            $this->fail('The tool did not throw.');
        } catch (ValidationException $exception) {
            $this->assertSame([$message], $exception->validator->errors()->all());
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidLimitProvider(): array
    {
        return [
            'Zero' => [['limit' => 0], 'The limit field must be between 1 and 20.'],
            'Above the page size' => [['limit' => 21], 'The limit field must be between 1 and 20.'],
            'The limit of the failure' => [['limit' => 50], 'The limit field must be between 1 and 20.'],
            'Not a number' => [['limit' => 'ten'], 'The limit field must be an integer.'],
            'Page zero' => [['page' => 0], 'The page field must be at least 1.'],
        ];
    }

    #[Test]
    public function two_wrong_arguments_give_two_messages_in_one_result(): void
    {
        try {
            (new ListTrips(User::factory()->create()))->handle(new Request(['status' => 'finished', 'limit' => 100]));
            $this->fail('The tool did not throw.');
        } catch (ValidationException $exception) {
            $this->assertSame([
                'The status must be one of: requested, matched, en_route, in_progress, completed, cancelled.',
                'The limit field must be between 1 and 20.',
            ], $exception->validator->errors()->all());
        }
    }

    #[Test]
    public function a_null_status_and_a_null_limit_are_the_defaults(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->count(6)->create();

        $data = json_decode((new ListTrips($user))->handle(new Request(['status' => null, 'limit' => null])), true)['data'];

        $this->assertCount(ListTrips::DefaultLimit, $data);
    }
}
