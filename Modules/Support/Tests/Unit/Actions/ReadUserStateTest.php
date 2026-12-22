<?php

namespace Modules\Support\Tests\Unit\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Models\Payment;
use Modules\Shared\Support\Money;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Trips\Models\Trip;
use Modules\Users\Actions\GrantRole;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReadUserStateTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_rider_without_an_open_trip_and_without_an_unpaid_trip_has_none_of_them(): void
    {
        $rider = User::factory()->create();
        Trip::factory()->for($rider, 'rider')->paid()->create();
        Trip::factory()->for($rider, 'rider')->cancelled()->create();

        $state = ReadUserState::make()->handle($rider, Channel::UserApp);

        $this->assertSame([Role::Rider], $state->roles);
        $this->assertSame([null, null, null], [$state->openTrip, $state->unpaidTrip, $state->toPay]);
    }

    #[Test]
    public function the_open_trip_of_a_rider_is_the_trip_that_is_not_completed_or_cancelled(): void
    {
        $rider = User::factory()->create();
        Trip::factory()->for($rider, 'rider')->paid()->create();
        $open = Trip::factory()->for($rider, 'rider')->inProgress()->create();

        $this->assertTrue(ReadUserState::make()->handle($rider, Channel::UserApp)->openTrip?->is($open));
    }

    #[Test]
    public function the_unpaid_trip_has_what_it_still_owes_after_its_succeeded_payments(): void
    {
        $rider = User::factory()->create();
        Trip::factory()->for($rider, 'rider')->paid()->create();
        $unpaid = $this->unpaidTrip($rider, 7269);
        Payment::factory()->for($unpaid)->succeeded()->create(['amount' => Money::fromInt(2000, $unpaid->final_fare?->getCurrency() ?? new Currency('AED'))]);

        $state = ReadUserState::make()->handle($rider, Channel::UserApp);

        $this->assertTrue($state->unpaidTrip?->is($unpaid));
        $this->assertSame('5269', $state->toPay?->getAmount());
    }

    #[Test]
    public function a_user_who_rides_and_drives_has_the_two_roles_and_in_each_app_the_open_trip_of_that_role(): void
    {
        $karim = GrantRole::make()->handle(User::factory()->create(), Role::Driver);
        $ridden = Trip::factory()->for($karim, 'rider')->requested()->create();
        $driven = Trip::factory()->enRoute()->create(['driver_id' => $karim->id]);

        $userApp = ReadUserState::make()->handle($karim, Channel::UserApp);
        $driverApp = ReadUserState::make()->handle($karim->fresh(), Channel::DriverApp);

        $this->assertSame([Role::Rider, Role::Driver], $userApp->roles);
        $this->assertSame([Role::Rider, Role::Driver], $driverApp->roles);
        $this->assertTrue($userApp->openTrip?->is($ridden));
        $this->assertTrue($driverApp->openTrip?->is($driven));
    }

    #[Test]
    public function in_the_driver_app_the_state_has_no_unpaid_trip_because_only_the_user_app_pays_it(): void
    {
        $karim = GrantRole::make()->handle(User::factory()->create(), Role::Driver);
        $this->unpaidTrip($karim, 4500);

        $state = ReadUserState::make()->handle($karim, Channel::DriverApp);

        $this->assertSame([null, null, null], [$state->openTrip, $state->unpaidTrip, $state->toPay]);
    }

    #[Test]
    public function the_role_admin_is_not_in_the_state(): void
    {
        $amal = GrantRole::make()->handle(User::factory()->create(), Role::Admin);

        $this->assertSame([Role::Rider], ReadUserState::make()->handle($amal, Channel::UserApp)->roles);
    }

    #[Test]
    public function the_state_takes_four_queries_at_most(): void
    {
        $rider = User::factory()->create();
        Trip::factory()->for($rider, 'rider')->paid()->count(5)->create();
        $this->unpaidTrip($rider, 7269);
        $rider = $rider->fresh();

        DB::enableQueryLog();
        ReadUserState::make()->handle($rider, Channel::UserApp);

        $this->assertLessThanOrEqual(4, count(DB::getQueryLog()));
    }

    #[Test]
    public function the_prompt_with_the_state_has_no_name_no_email_address_and_no_id_of_the_user(): void
    {
        $rider = User::factory()->create(['id' => 987654, 'name' => 'Sara Nasser', 'email' => 'sara.nasser@oktopus.test']);
        $this->unpaidTrip($rider, 7269);

        $prompt = QuestionPrompt::for('Why can I not request a trip?', CarbonImmutable::parse('2026-12-01 10:00', 'Asia/Dubai'), ReadUserState::make()->handle($rider, Channel::UserApp));

        $this->assertStringContainsString('72.69 AED to pay', $prompt);

        foreach (['Sara', 'Nasser', 'sara.nasser@oktopus.test', '987654'] as $value) {
            $this->assertStringNotContainsString($value, $prompt, $value);
        }
    }

    /**
     * A completed trip with a failed payment of its final fare.
     */
    private function unpaidTrip(User $rider, int $finalFare): Trip
    {
        $trip = Trip::factory()->for($rider, 'rider')->completed()->create();
        $trip->update(['final_fare' => Money::fromInt($finalFare, $trip->final_fare?->getCurrency() ?? new Currency('AED'))]);
        Payment::factory()->for($trip)->failed()->create(['amount' => $trip->final_fare]);

        return $trip;
    }
}
