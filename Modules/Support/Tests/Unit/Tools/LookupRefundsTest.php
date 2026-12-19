<?php

namespace Modules\Support\Tests\Unit\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\Refund;
use Modules\Shared\Support\Money;
use Modules\Support\Tools\LookupRefunds;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LookupRefundsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function its_name_is_the_name_of_the_class_and_its_schema_has_one_required_trip_id(): void
    {
        $tool = new LookupRefunds(User::factory()->make());
        $schema = (new ObjectSchema($tool->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame('LookupRefunds', ToolNameResolver::resolve($tool));
        $this->assertStringContainsString('only an admin decides a refund', $tool->description());
        $this->assertSame(['trip_id'], $schema['required']);
    }

    #[Test]
    public function it_returns_the_refunds_of_the_trip_newest_first_with_their_state_and_no_reference_of_the_payment_provider(): void
    {
        $rider = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $trip = Trip::factory()->for($rider, 'rider')->paid()->create();
        $payment = $trip->payments()->firstOrFail();
        $confirmed = Refund::factory()->create(['payment_id' => $payment->id, 'amount' => Money::fromInt(500, new Currency('AED')), 'created_at' => '2026-10-06 12:02:10']);
        Refund::factory()->create(['payment_id' => $payment->id, 'amount' => Money::fromInt(129, new Currency('AED')), 'provider_reference_id' => null, 'created_at' => '2026-10-07 08:00:00']);

        $result = (new LookupRefunds($rider))->handle(new Request(['trip_id' => $trip->id]));

        $this->assertSame(<<<TEXT
            Trip {$trip->id}. Refunds: 2, newest first.
            Amounts are in AED. Times are in the time zone of the user: Asia/Dubai.
            confirmed: the payment provider accepted the refund. waiting: the payment provider has not answered yet.

            time | payment | amount | state
            2026-10-07 12:00 | {$payment->id} | 1.29 | waiting
            2026-10-06 16:02 | {$payment->id} | 5.00 | confirmed
            TEXT, $result);
        $this->assertStringNotContainsString((string) $confirmed->provider_reference_id, $result);
    }

    #[Test]
    public function a_trip_without_a_refund_says_so(): void
    {
        $rider = User::factory()->create();
        $trip = Trip::factory()->for($rider, 'rider')->paid()->create();

        $this->assertSame("Trip {$trip->id} has no refund.", (new LookupRefunds($rider))->handle(new Request(['trip_id' => $trip->id])));
    }

    #[Test]
    public function the_trip_of_a_different_rider_and_a_trip_that_the_user_drove_give_a_sentence_and_no_refund(): void
    {
        $user = User::factory()->create();
        $otherRiders = Trip::factory()->paid()->create();
        $driven = Trip::factory()->paid()->create(['driver_id' => $user->id]);
        Refund::factory()->create(['payment_id' => $otherRiders->payments()->firstOrFail()->id]);
        Refund::factory()->create(['payment_id' => $driven->payments()->firstOrFail()->id]);

        $this->assertSame("No trip with the id {$otherRiders->id} belongs to this user.", (new LookupRefunds($user))->handle(new Request(['trip_id' => $otherRiders->id])));
        $this->assertSame("No trip with the id {$driven->id} belongs to this user.", (new LookupRefunds($user))->handle(new Request(['trip_id' => $driven->id])));
    }

    #[Test]
    public function ten_refunds_are_below_the_maximum_size(): void
    {
        $rider = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $trip = Trip::factory()->for($rider, 'rider')->paid()->create(['id' => 9_000_000]);
        $payment = Payment::factory()->succeeded()->create(['id' => 9_000_000, 'trip_id' => $trip->id, 'amount' => Money::fromInt(999_999, new Currency('AED'))]);
        Refund::factory()->count(10)->create(['payment_id' => $payment->id, 'amount' => Money::fromInt(99_999, new Currency('AED'))]);

        $result = (new LookupRefunds($rider))->handle(new Request(['trip_id' => $trip->id]));

        $this->assertStringContainsString('Refunds: 10, newest first.', $result);
        $this->assertLessThan(LookupRefunds::MaxResultCharacters, mb_strlen($result), 'The largest result has '.mb_strlen($result).' characters.');
    }

    #[Test]
    public function a_trip_id_that_is_missing_is_refused(): void
    {
        try {
            (new LookupRefunds(User::factory()->create()))->handle(new Request([]));
            $this->fail('The tool did not throw.');
        } catch (ValidationException $exception) {
            $this->assertSame(['The trip id field is required.'], $exception->validator->errors()->all());
        }
    }
}
