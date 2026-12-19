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
use Modules\Support\Tests\Support\ReadsToolResults;
use Modules\Support\Tools\ListTrips;
use Modules\Support\Tools\Results\TripList;
use Modules\Trips\Enums\TripStatus;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ListTripsTest extends TestCase
{
    use ReadsToolResults,
        RefreshDatabase;

    #[Test]
    public function its_name_is_the_name_of_the_class(): void
    {
        $this->assertSame('ListTrips', ToolNameResolver::resolve(new ListTrips(User::factory()->make())));
    }

    #[Test]
    public function its_description_says_what_it_lists_where_the_sum_is_when_to_call_it_and_which_tool_comes_next(): void
    {
        $description = (new ListTrips(User::factory()->make()))->description();

        $this->assertStringContainsString('trips of the user, newest first', $description);
        $this->assertStringContainsString('names no trip id', $description);
        $this->assertStringContainsString('Then call LookupTrip', $description);
        $this->assertStringContainsString('for a total, take the sum from the header', $description);
        $this->assertStringContainsString('For the trips of a period, give from and to', $description);
    }

    #[Test]
    public function its_schema_names_each_trip_status_the_dates_the_bound_of_the_limit_and_the_page(): void
    {
        $schema = (new ObjectSchema((new ListTrips(User::factory()->make()))->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame(['status', 'from', 'to', 'limit', 'page'], array_keys($schema['properties']));
        $this->assertSame('string', $schema['properties']['status']['type']);
        $this->assertSame(array_column(TripStatus::cases(), 'value'), $schema['properties']['status']['enum']);
        $this->assertSame('date', $schema['properties']['from']['format']);
        $this->assertSame('date', $schema['properties']['to']['format']);
        $this->assertSame('integer', $schema['properties']['limit']['type']);
        $this->assertSame(1, $schema['properties']['limit']['minimum']);
        $this->assertSame(ListTrips::MaxLimit, $schema['properties']['limit']['maximum']);
        $this->assertSame('integer', $schema['properties']['page']['type']);
        $this->assertSame(1, $schema['properties']['page']['minimum']);
        $this->assertArrayNotHasKey('required', $schema);
    }

    #[Test]
    public function without_arguments_it_returns_the_five_newest_trips_of_the_user_newest_first(): void
    {
        $user = $this->rider();
        $trips = Trip::factory()->for($user, 'rider')->paid()->count(6)->create();

        $result = (new ListTrips($user))->handle(new Request);

        $this->assertStringStartsWith('Trips 1 to 5 of 6 that match, newest first. Page 1 of 2: page 2 has older trips.', $result);
        $rows = $this->rows($result, TripList::Columns);
        $this->assertSame($trips->sortByDesc('id')->take(5)->map(fn (Trip $trip): string => (string) $trip->id)->values()->all(), array_column($rows, 'id'));
        $this->assertSame(['completed', number_format((float) $trips->last()->final_fare?->toDecimal(), 2, '.', ''), 'paid'], [$rows[0]['status'], $rows[0]['final fare'], $rows[0]['paid']]);
    }

    #[Test]
    public function the_rows_come_from_the_transformer_in_the_time_zone_of_the_user_with_no_coordinates_and_no_city(): void
    {
        $user = $this->rider();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create([
            'created_at' => '2026-11-30 21:28:00',
            'estimate' => Money::fromInt(4498, new Currency('AED')),
            'final_fare' => Money::fromInt(4607, new Currency('AED')),
        ]);

        $result = (new ListTrips($user))->handle(new Request);

        $this->assertSame([['id' => (string) $trip->id, 'requested' => '2026-12-01 01:28', 'status' => 'completed', 'estimate' => '44.98', 'final fare' => '46.07', 'paid' => 'paid']], $this->rows($result, TripList::Columns));
        $this->assertStringNotContainsString((string) $trip->pickup->latitude, $result);
        $this->assertStringNotContainsString((string) $trip->dropoff->longitude, $result);
        $this->assertStringNotContainsString('4498', $result);
        $this->assertStringNotContainsString($trip->city->name, $result);
    }

    #[Test]
    public function the_header_has_the_sum_of_the_final_fares_of_the_completed_trips_on_all_pages_and_not_on_the_page(): void
    {
        $user = $this->rider();
        Trip::factory()->for($user, 'rider')->paid()->count(3)->sequence(
            ['final_fare' => Money::fromInt(1000, new Currency('AED'))],
            ['final_fare' => Money::fromInt(2050, new Currency('AED'))],
            ['final_fare' => Money::fromInt(3000, new Currency('AED'))],
        )->create();
        Trip::factory()->for($user, 'rider')->completed()->create(['final_fare' => Money::fromInt(1500, new Currency('AED'))]);
        Trip::factory()->for($user, 'rider')->cancelled()->create();

        $result = (new ListTrips($user))->handle(new Request(['limit' => 1]));

        $this->assertStringContainsString("\nCompleted trips that match: 4. Their final fares add up to 75.50 AED. Not fully paid: 1.\n", $result);
        $this->assertCount(1, $this->rows($result, TripList::Columns));
    }

    #[Test]
    public function the_sum_follows_the_filter(): void
    {
        $user = $this->rider();
        Trip::factory()->for($user, 'rider')->paid()->create(['created_at' => '2026-10-15 10:00:00', 'final_fare' => Money::fromInt(1000, new Currency('AED'))]);
        Trip::factory()->for($user, 'rider')->paid()->create(['created_at' => '2026-11-15 10:00:00', 'final_fare' => Money::fromInt(9900, new Currency('AED'))]);

        $result = (new ListTrips($user))->handle(new Request(['from' => '2026-10-01', 'to' => '2026-10-31']));

        $this->assertStringContainsString("\nFilter: requested from 2026-10-01 to 2026-10-31.\nCompleted trips that match: 1. Their final fares add up to 10.00 AED. Not fully paid: 0.\n", $result);
    }

    #[Test]
    public function from_and_to_are_days_in_the_time_zone_of_the_user(): void
    {
        $user = $this->rider();
        $lastOfOctober = Trip::factory()->for($user, 'rider')->paid()->create(['created_at' => '2026-10-31 19:59:59']);
        $firstOfNovember = Trip::factory()->for($user, 'rider')->paid()->create(['created_at' => '2026-10-31 20:00:00']);
        $lastOfNovember = Trip::factory()->for($user, 'rider')->paid()->create(['created_at' => '2026-11-30 19:59:59']);
        Trip::factory()->for($user, 'rider')->paid()->create(['created_at' => '2026-11-30 20:00:00']);

        $november = (new ListTrips($user))->handle(new Request(['from' => '2026-11-01', 'to' => '2026-11-30']));
        $october = (new ListTrips($user))->handle(new Request(['to' => '2026-10-31']));

        $this->assertSame([(string) $lastOfNovember->id, (string) $firstOfNovember->id], $this->column($november, TripList::Columns, 'id'));
        $this->assertSame([(string) $lastOfOctober->id], $this->column($october, TripList::Columns, 'id'));
        $this->assertStringContainsString("\nFilter: requested to 2026-10-31.\n", $october);
    }

    #[Test]
    public function a_status_and_a_period_together_give_the_trips_of_both(): void
    {
        $user = $this->rider();
        $cancelled = Trip::factory()->for($user, 'rider')->cancelled()->create(['created_at' => '2026-11-10 10:00:00']);
        Trip::factory()->for($user, 'rider')->cancelled()->create(['created_at' => '2026-10-10 10:00:00']);
        Trip::factory()->for($user, 'rider')->paid()->create(['created_at' => '2026-11-11 10:00:00']);

        $result = (new ListTrips($user))->handle(new Request(['status' => 'cancelled', 'from' => '2026-11-01', 'to' => '2026-11-30']));

        $this->assertSame([(string) $cancelled->id], $this->column($result, TripList::Columns, 'id'));
        $this->assertStringContainsString("\nFilter: status cancelled, requested from 2026-11-01 to 2026-11-30.\nCompleted trips that match: 0.\n", $result);
    }

    #[Test]
    public function a_page_returns_the_trips_after_the_trips_of_the_pages_before_it(): void
    {
        $user = $this->rider();
        $trips = Trip::factory()->for($user, 'rider')->paid()->count(5)->create()->sortByDesc('id')->map(fn (Trip $trip): string => (string) $trip->id)->values();

        $first = (new ListTrips($user))->handle(new Request(['limit' => 2]));
        $third = (new ListTrips($user))->handle(new Request(['limit' => 2, 'page' => 3]));

        $this->assertSame($trips->slice(0, 2)->values()->all(), $this->column($first, TripList::Columns, 'id'));
        $this->assertSame($trips->slice(4, 1)->values()->all(), $this->column($third, TripList::Columns, 'id'));
        $this->assertStringStartsWith('Trips 5 to 5 of 5 that match, newest first. Page 3 of 3: no older trips match.', $third);
    }

    #[Test]
    public function a_page_after_the_last_page_says_where_the_trips_are(): void
    {
        $user = $this->rider();
        Trip::factory()->for($user, 'rider')->paid()->count(2)->create();

        $this->assertSame('Page 2 has no trips. The 2 trips that match are on pages 1 to 1.', (new ListTrips($user))->handle(new Request(['limit' => 2, 'page' => 2])));
    }

    #[Test]
    public function it_returns_only_the_trips_of_the_user_and_the_sum_counts_only_them(): void
    {
        $user = $this->rider();
        $own = Trip::factory()->for($user, 'rider')->paid()->create(['final_fare' => Money::fromInt(1000, new Currency('AED'))]);
        Trip::factory()->paid()->count(3)->create();

        $result = (new ListTrips($user))->handle(new Request(['limit' => 20]));

        $this->assertSame([(string) $own->id], $this->column($result, TripList::Columns, 'id'));
        $this->assertStringContainsString('Completed trips that match: 1. Their final fares add up to 10.00 AED.', $result);
    }

    #[Test]
    public function a_user_who_is_a_driver_and_a_rider_sees_only_the_trips_they_requested(): void
    {
        $user = $this->rider();
        $requested = Trip::factory()->for($user, 'rider')->paid()->create();
        Trip::factory()->paid()->count(2)->create(['driver_id' => $user->id]);

        $result = (new ListTrips($user))->handle(new Request(['limit' => 20]));

        $this->assertSame([(string) $requested->id], $this->column($result, TripList::Columns, 'id'));
        $this->assertStringStartsWith('Trips 1 to 1 of 1 that match', $result);
    }

    #[Test]
    public function no_trip_that_matches_gives_a_sentence_with_the_filter_and_not_an_empty_list(): void
    {
        $user = $this->rider();
        Trip::factory()->for($user, 'rider')->paid()->create(['created_at' => '2026-09-01 10:00:00']);

        $this->assertSame('The user has no trip that matches. Filter: status cancelled.', (new ListTrips($user))->handle(new Request(['status' => 'cancelled'])));
        $this->assertSame('The user has no trip that matches. Filter: requested from 2026-08-01 to 2026-08-31.', (new ListTrips($user))->handle(new Request(['from' => '2026-08-01', 'to' => '2026-08-31'])));
        $this->assertSame('The user has no trip that matches. Filter: none, each trip of the user.', (new ListTrips($this->rider()))->handle(new Request));
    }

    #[Test]
    public function the_largest_page_is_below_the_maximum_size_of_a_result(): void
    {
        $user = $this->rider();
        $amount = Money::fromInt(999_999, new Currency('AED'));
        Trip::factory()->for($user, 'rider')->completed()->count(ListTrips::MaxLimit)->sequence(fn ($sequence): array => ['id' => 9_000_000 + $sequence->index])->create([
            'created_at' => '2026-11-15 10:00:00',
            'estimate' => $amount,
            'final_fare' => $amount,
        ])->each(fn (Trip $trip) => Payment::factory()->succeeded()->create(['trip_id' => $trip->id, 'amount' => Money::fromInt(100, new Currency('AED'))]));

        $result = (new ListTrips($user))->handle(new Request(['status' => 'completed', 'from' => '2026-11-01', 'to' => '2026-11-30', 'limit' => ListTrips::MaxLimit]));

        $this->assertCount(ListTrips::MaxLimit, $this->rows($result, TripList::Columns));
        $this->assertSame('partly', $this->rows($result, TripList::Columns)[0]['paid']);
        $this->assertLessThan(ListTrips::MaxResultCharacters, mb_strlen($result), "The largest page has {$this->length($result)} characters.");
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
    public function a_limit_a_page_or_a_date_that_is_not_valid_is_refused(array $arguments, string $message): void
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
            'A date in a different form' => [['from' => '1 October 2026'], 'The from date must be a date in the form YYYY-MM-DD.'],
            'A day that does not exist' => [['to' => '2026-02-30'], 'The to date must be a date in the form YYYY-MM-DD.'],
            'A to before the from' => [['from' => '2026-11-01', 'to' => '2026-10-31'], 'The to date must be the same as the from date or after it.'],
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
        $user = $this->rider();
        Trip::factory()->for($user, 'rider')->paid()->count(6)->create();

        $result = (new ListTrips($user))->handle(new Request(['status' => null, 'limit' => null, 'from' => null, 'to' => null]));

        $this->assertCount(ListTrips::DefaultLimit, $this->rows($result, TripList::Columns));
    }

    /**
     * A rider in Dubai, as each user of the demo data.
     */
    private function rider(): User
    {
        return User::factory()->create(['timezone' => 'Asia/Dubai']);
    }

    private function length(string $result): int
    {
        return mb_strlen($result);
    }
}
