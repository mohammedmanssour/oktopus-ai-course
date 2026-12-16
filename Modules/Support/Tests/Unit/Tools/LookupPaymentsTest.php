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
use Modules\Support\Tools\LookupPayments;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LookupPaymentsTest extends TestCase
{
    use RefreshDatabase;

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
    }

    #[Test]
    public function its_schema_names_each_payment_status_and_the_bound_of_the_limit(): void
    {
        $schema = (new ObjectSchema((new LookupPayments(User::factory()->make()))->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame(['status', 'limit'], array_keys($schema['properties']));
        $this->assertSame(array_column(PaymentStatus::cases(), 'value'), $schema['properties']['status']['enum']);
        $this->assertSame(1, $schema['properties']['limit']['minimum']);
        $this->assertSame(LookupPayments::MaxLimit, $schema['properties']['limit']['maximum']);
        $this->assertArrayNotHasKey('required', $schema);
    }

    #[Test]
    public function without_arguments_it_returns_the_five_newest_payments_of_the_user_newest_first_with_the_id_of_each_trip(): void
    {
        $user = User::factory()->create();
        $trips = Trip::factory()->for($user, 'rider')->paid()->count(6)->create();

        $data = json_decode((new LookupPayments($user))->handle(new Request), true)['data'];

        $this->assertCount(LookupPayments::DefaultLimit, $data);
        $this->assertSame($trips->sortByDesc('id')->take(5)->pluck('id')->values()->all(), array_column($data, 'trip_id'));
        $this->assertSame('succeeded', $data[0]['status']);
        $this->assertSame($trips->last()->final_fare?->toDecimal(), (float) $data[0]['amount']['decimal']);
    }

    #[Test]
    public function the_result_is_the_payment_as_the_api_shows_it_to_the_rider_plus_the_id_of_the_trip(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $payment = $trip->payments()->firstOrFail();

        $data = json_decode((new LookupPayments($user))->handle(new Request), true)['data'];

        $this->assertSame(['id', 'currency', 'amount', 'status', 'created_at', 'trip_id'], array_keys($data[0]));
        $this->assertSame($payment->id, $data[0]['id']);
        $this->assertSame($trip->id, $data[0]['trip_id']);
        $this->assertSame($payment->amount->transform()['formatted'], $data[0]['amount']['formatted']);
        $this->assertArrayNotHasKey('provider_reference_id', $data[0]);
        $this->assertArrayNotHasKey('billing_profile_id', $data[0]);
    }

    #[Test]
    public function a_status_returns_only_the_payments_at_that_status(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $authorized = Payment::factory()->authorized()->create(['trip_id' => $trip->id]);

        $data = json_decode((new LookupPayments($user))->handle(new Request(['status' => 'authorized'])), true)['data'];

        $this->assertSame([$authorized->id], array_column($data, 'id'));
    }

    #[Test]
    public function a_limit_bounds_the_result(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->count(3)->create();

        $data = json_decode((new LookupPayments($user))->handle(new Request(['limit' => 2])), true)['data'];

        $this->assertCount(2, $data);
    }

    #[Test]
    public function it_returns_only_the_payments_of_the_trips_of_the_user(): void
    {
        $user = User::factory()->create();
        $own = Trip::factory()->for($user, 'rider')->paid()->create();
        Trip::factory()->paid()->count(3)->create();

        $data = json_decode((new LookupPayments($user))->handle(new Request(['limit' => 20])), true)['data'];

        $this->assertSame([$own->id], array_column($data, 'trip_id'));
    }

    #[Test]
    public function a_user_who_is_a_driver_and_a_rider_sees_only_the_payments_of_the_trips_they_requested(): void
    {
        $user = User::factory()->create();
        $requested = Trip::factory()->for($user, 'rider')->paid()->create();
        Trip::factory()->paid()->create(['driver_id' => $user->id]);

        $data = json_decode((new LookupPayments($user))->handle(new Request(['limit' => 20])), true)['data'];

        $this->assertSame([$requested->id], array_column($data, 'trip_id'));
    }

    #[Test]
    public function the_refunds_of_a_payment_are_not_in_the_result(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        $refund = Refund::factory()->create(['payment_id' => $trip->payments()->firstOrFail()->id]);

        $result = (new LookupPayments($user))->handle(new Request);

        $this->assertArrayNotHasKey('refunds', json_decode($result, true)['data'][0]);
        $this->assertStringNotContainsString((string) $refund->provider_reference_id, $result);
    }

    #[Test]
    public function no_payment_that_matches_gives_a_sentence_and_not_an_empty_list(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->create();

        $this->assertSame('The user has no payment that matches.', (new LookupPayments($user))->handle(new Request(['status' => 'released'])));
        $this->assertSame('The user has no payment that matches.', (new LookupPayments(User::factory()->create()))->handle(new Request));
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
    public function a_limit_outside_the_bound_or_not_a_number_is_refused(array $arguments, string $message): void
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
        ];
    }
}
