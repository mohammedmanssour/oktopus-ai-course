<?php

namespace Modules\Support\Tests\Unit\Prompts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use LogicException;
use Modules\Shared\Support\Money;
use Modules\Support\Data\UserStateData;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Prompts\RequestContext;
use Modules\Trips\Enums\TripStatus;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RequestContextTest extends TestCase
{
    #[Test]
    public function a_question_gives_the_moment_the_app_the_role_and_the_user_data_block_between_the_tags(): void
    {
        $this->assertSame(
            implode("\n", [
                '<request_context>',
                'Asked on: Tuesday, 1 December 2026, at 10:00, in the time zone of the user: Asia/Dubai.',
                'App: the user app.',
                'Role of the user: rider.',
                'Roles of the user in Oktopus: rider.',
                'Open trip of the user as a rider: none.',
                'Unpaid trip of the user: none.',
                '</request_context>',
            ]),
            RequestContext::question(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Dubai'), Channel::UserApp, new UserStateData([Role::Rider])),
        );
    }

    #[Test]
    public function the_user_data_block_names_the_open_trip_with_its_status_and_the_unpaid_trip_with_the_amount_to_pay(): void
    {
        $block = RequestContext::question(self::askedAt(), Channel::UserApp, new UserStateData(
            [Role::Rider, Role::Driver],
            self::trip(290, TripStatus::InProgress),
            self::trip(260, TripStatus::Completed),
            Money::fromDecimal('72.69', new Currency('AED')),
        ));

        $this->assertStringContainsString(implode("\n", [
            'Roles of the user in Oktopus: rider and driver.',
            'Open trip of the user as a rider: trip 290, in progress.',
            'Unpaid trip of the user: trip 260, 72.69 AED to pay.',
            '</request_context>',
        ]), $block);
    }

    #[Test]
    public function in_the_driver_app_the_open_trip_is_the_trip_that_the_user_drives_and_the_block_has_no_unpaid_trip(): void
    {
        $block = RequestContext::question(self::askedAt(), Channel::DriverApp, new UserStateData([Role::Rider, Role::Driver], self::trip(291, TripStatus::EnRoute)));

        $this->assertStringContainsString("Role of the user: driver.\nRoles of the user in Oktopus: rider and driver.\nOpen trip of the user as a driver: trip 291, en route.\n</request_context>", $block);
        $this->assertStringNotContainsString('Unpaid trip', $block);
    }

    #[Test]
    public function a_user_without_a_role_of_an_app_has_the_roles_none(): void
    {
        $this->assertStringContainsString('Roles of the user in Oktopus: none.', RequestContext::question(self::askedAt(), Channel::UserApp, new UserStateData([])));
    }

    #[Test]
    public function the_moment_is_in_the_time_zone_that_the_action_gives(): void
    {
        $block = RequestContext::question(CarbonImmutable::parse('2026-11-30 21:28:00', 'UTC')->setTimezone('Asia/Dubai'), Channel::UserApp, new UserStateData([Role::Rider]));

        $this->assertStringContainsString('Asked on: Tuesday, 1 December 2026, at 01:28, in the time zone of the user: Asia/Dubai.', $block);
    }

    #[Test]
    public function the_role_is_the_role_of_the_app_and_not_of_the_account(): void
    {
        $askedAt = CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Dubai');

        $this->assertStringContainsString("App: the driver app.\nRole of the user: driver.", RequestContext::question($askedAt, Channel::DriverApp, new UserStateData([Role::Rider, Role::Driver])));
        $this->assertStringContainsString("App: the user app.\nRole of the user: rider.", RequestContext::question($askedAt, Channel::UserApp, new UserStateData([Role::Rider, Role::Driver])));
    }

    #[Test]
    public function a_support_request_gives_its_id_the_moment_when_the_writer_sent_it_the_app_and_the_role(): void
    {
        $supportRequest = new SupportRequest(['channel' => Channel::DriverApp, 'body' => 'Hello']);
        $supportRequest->id = 22;
        $supportRequest->created_at = Carbon::parse('2026-11-11 11:00:00', 'UTC');
        $supportRequest->setRelation('user', User::factory()->make(['timezone' => 'Asia/Dubai']));

        $this->assertSame(
            implode("\n", [
                '<request_context>',
                'Support request: 22.',
                'Sent on: Wednesday, 11 November 2026, at 15:00, in the time zone of the writer: Asia/Dubai.',
                'App: the driver app.',
                'Role of the writer: driver.',
                '</request_context>',
            ]),
            RequestContext::supportRequest($supportRequest),
        );
    }

    #[Test]
    public function the_admin_panel_has_no_block_of_a_request(): void
    {
        $this->expectException(LogicException::class);

        RequestContext::question(self::askedAt(), Channel::AdminPanel, new UserStateData([Role::Rider]));
    }

    private static function askedAt(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Dubai');
    }

    private static function trip(int $id, TripStatus $status): Trip
    {
        $trip = new Trip(['status' => $status]);
        $trip->id = $id;

        return $trip;
    }
}
