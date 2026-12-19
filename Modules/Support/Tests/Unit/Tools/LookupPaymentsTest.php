<?php

namespace Modules\Support\Tests\Unit\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Billing\Enums\PaymentStatus;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\Refund;
use Modules\Shared\Support\Money;
use Modules\Support\Tests\Support\ReadsToolResults;
use Modules\Support\Tools\LookupPayments;
use Modules\Support\Tools\Results\PaymentList;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LookupPaymentsTest extends TestCase
{
    use ReadsToolResults,
        RefreshDatabase;

    #[Test]
    public function its_name_is_the_name_of_the_class(): void
    {
        $this->assertSame('LookupPayments', ToolNameResolver::resolve(new LookupPayments(User::factory()->make())));
    }

    #[Test]
    public function its_description_says_what_it_lists_when_to_call_it_and_which_tools_read_the_trips(): void
    {
        $description = (new LookupPayments(User::factory()->make()))->description();

        $this->assertStringContainsString('payments of the user, newest first', $description);
        $this->assertStringContainsString('names no trip', $description);
        $this->assertStringContainsString('call LookupTrip', $description);
        $this->assertStringContainsString('call ListTrips', $description);
        $this->assertStringContainsString('Refunds are not in the list', $description);
        $this->assertStringContainsString('For the payments of a period, give from and to', $description);
    }

    #[Test]
    public function its_schema_names_each_payment_status_the_dates_the_bound_of_the_limit_and_the_page(): void
    {
        $schema = (new ObjectSchema((new LookupPayments(User::factory()->make()))->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame(['status', 'from', 'to', 'limit', 'page'], array_keys($schema['properties']));
        $this->assertSame(array_column(PaymentStatus::cases(), 'value'), $schema['properties']['status']['enum']);
        $this->assertSame('date', $schema['properties']['from']['format']);
        $this->assertSame(1, $schema['properties']['limit']['minimum']);
        $this->assertSame(LookupPayments::MaxLimit, $schema['properties']['limit']['maximum']);
        $this->assertSame(1, $schema['properties']['page']['minimum']);
        $this->assertArrayNotHasKey('required', $schema);
    }

    #[Test]
    public function without_arguments_it_returns_the_five_newest_payments_of_the_user_newest_first_with_the_id_of_each_trip(): void
    {
        $user = User::factory()->create();
        $trips = Trip::factory()->for($user, 'rider')->paid()->count(6)->create();

        $result = (new LookupPayments($user))->handle(new Request);

        $this->assertStringStartsWith('Payments 1 to 5 of 6 that match, newest first. Page 1 of 2: page 2 has older payments.', $result);
        $rows = $this->rows($result, PaymentList::Columns);
        $this->assertSame($trips->sortByDesc('id')->take(5)->map(fn (Trip $trip): string => (string) $trip->id)->values()->all(), array_column($rows, 'trip'));
        $this->assertSame(['succeeded', number_format((float) $trips->last()->final_fare?->toDecimal(), 2, '.', '')], [$rows[0]['status'], $rows[0]['amount']]);
    }

    #[Test]
    public function the_row_is_the_payment_as_the_api_shows_it_in_the_time_zone_of_the_user_without_the_provider_reference(): void
    {
        $user = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $trip = Trip::factory()->for($user, 'rider')->paid()->create(['final_fare' => Money::fromInt(4607, new Currency('AED'))]);
        $payment = $trip->payments()->firstOrFail();
        $payment->forceFill(['created_at' => '2026-11-28 10:24:28'])->save();

        $result = (new LookupPayments($user))->handle(new Request);

        $this->assertSame([['time' => '2026-11-28 14:24', 'trip' => (string) $trip->id, 'amount' => '46.07', 'status' => 'succeeded']], $this->rows($result, PaymentList::Columns));
        $this->assertStringNotContainsString((string) $payment->provider_reference_id, $result);
    }

    #[Test]
    public function a_status_returns_only_the_payments_at_that_status(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        Payment::factory()->authorized()->create(['trip_id' => $trip->id]);

        $result = (new LookupPayments($user))->handle(new Request(['status' => 'authorized']));

        $this->assertSame(['authorized'], $this->column($result, PaymentList::Columns, 'status'));
        $this->assertStringContainsString("\nFilter: status authorized.\n", $result);
    }

    #[Test]
    public function from_and_to_are_days_in_the_time_zone_of_the_user(): void
    {
        $user = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $trip->payments()->firstOrFail()->forceFill(['created_at' => '2026-10-31 20:00:00'])->save();
        Payment::factory()->succeeded()->create(['trip_id' => $trip->id, 'created_at' => '2026-10-31 19:59:59']);

        $result = (new LookupPayments($user))->handle(new Request(['from' => '2026-11-01', 'to' => '2026-11-30']));

        $this->assertSame(['2026-11-01 00:00'], $this->column($result, PaymentList::Columns, 'time'));
        $this->assertStringContainsString("\nFilter: made from 2026-11-01 to 2026-11-30.\n", $result);
    }

    #[Test]
    public function a_page_returns_the_payments_after_the_payments_of_the_pages_before_it(): void
    {
        $user = User::factory()->create();
        $trips = Trip::factory()->for($user, 'rider')->paid()->count(3)->create()->sortByDesc('id')->map(fn (Trip $trip): string => (string) $trip->id)->values();

        $second = (new LookupPayments($user))->handle(new Request(['limit' => 2, 'page' => 2]));

        $this->assertSame([$trips[2]], $this->column($second, PaymentList::Columns, 'trip'));
        $this->assertStringStartsWith('Payments 3 to 3 of 3 that match, newest first. Page 2 of 2: no older payments match.', $second);
        $this->assertSame('Page 3 has no payments. The 3 payments that match are on pages 1 to 2.', (new LookupPayments($user))->handle(new Request(['limit' => 2, 'page' => 3])));
    }

    #[Test]
    public function it_returns_only_the_payments_of_the_trips_of_the_user(): void
    {
        $user = User::factory()->create();
        $own = Trip::factory()->for($user, 'rider')->paid()->create();
        Trip::factory()->paid()->count(3)->create();

        $result = (new LookupPayments($user))->handle(new Request(['limit' => 20]));

        $this->assertSame([(string) $own->id], $this->column($result, PaymentList::Columns, 'trip'));
    }

    #[Test]
    public function a_user_who_is_a_driver_and_a_rider_sees_only_the_payments_of_the_trips_they_requested(): void
    {
        $user = User::factory()->create();
        $requested = Trip::factory()->for($user, 'rider')->paid()->create();
        Trip::factory()->paid()->create(['driver_id' => $user->id]);

        $result = (new LookupPayments($user))->handle(new Request(['limit' => 20]));

        $this->assertSame([(string) $requested->id], $this->column($result, PaymentList::Columns, 'trip'));
    }

    #[Test]
    public function the_refunds_of_a_payment_are_not_in_the_result(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $refund = Refund::factory()->create(['payment_id' => $trip->payments()->firstOrFail()->id]);

        $result = (new LookupPayments($user))->handle(new Request);

        $this->assertStringNotContainsString('refund', strtolower($result));
        $this->assertStringNotContainsString((string) $refund->provider_reference_id, $result);
    }

    #[Test]
    public function no_payment_that_matches_gives_a_sentence_with_the_filter_and_not_an_empty_list(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->create();

        $this->assertSame('The user has no payment that matches. Filter: status released.', (new LookupPayments($user))->handle(new Request(['status' => 'released'])));
        $this->assertSame('The user has no payment that matches. Filter: none, each payment of the user.', (new LookupPayments(User::factory()->create()))->handle(new Request));
    }

    #[Test]
    public function the_largest_page_is_below_the_maximum_size_of_a_result(): void
    {
        $user = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $trip = Trip::factory()->for($user, 'rider')->completed()->create(['id' => 9_000_000]);
        Payment::factory()->authorized()->count(LookupPayments::MaxLimit)->create(['trip_id' => $trip->id, 'amount' => Money::fromInt(999_999, new Currency('AED')), 'created_at' => '2026-11-15 10:00:00']);

        $result = (new LookupPayments($user))->handle(new Request(['status' => 'authorized', 'from' => '2026-11-01', 'to' => '2026-11-30', 'limit' => LookupPayments::MaxLimit]));

        $this->assertCount(LookupPayments::MaxLimit, $this->rows($result, PaymentList::Columns));
        $this->assertLessThan(LookupPayments::MaxResultCharacters, mb_strlen($result), 'The largest page has '.mb_strlen($result).' characters.');
    }

    #[Test]
    public function a_status_that_is_not_a_payment_status_is_refused_with_a_message_that_names_the_statuses(): void
    {
        try {
            (new LookupPayments(User::factory()->create()))->handle(new Request(['status' => 'refunded']));
            $this->fail('The tool did not throw.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['The status must be one of: pending, authorized, succeeded, released, failed, cancelled.'],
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
            (new LookupPayments(User::factory()->create()))->handle(new Request($arguments));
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
            'Not a number' => [['limit' => 'five'], 'The limit field must be an integer.'],
            'Page zero' => [['page' => 0], 'The page field must be at least 1.'],
            'A to before the from' => [['from' => '2026-11-01', 'to' => '2026-10-31'], 'The to date must be the same as the from date or after it.'],
        ];
    }
}
