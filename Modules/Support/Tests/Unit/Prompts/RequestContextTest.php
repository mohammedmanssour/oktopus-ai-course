<?php

namespace Modules\Support\Tests\Unit\Prompts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use LogicException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Prompts\RequestContext;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RequestContextTest extends TestCase
{
    #[Test]
    public function a_question_gives_the_moment_the_app_and_the_role_between_the_tags(): void
    {
        $this->assertSame(
            implode("\n", [
                '<request_context>',
                'Asked on: Tuesday, 1 December 2026, at 10:00, in the time zone of the user: Asia/Dubai.',
                'App: the user app.',
                'Role of the user: rider.',
                '</request_context>',
            ]),
            RequestContext::question(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Dubai'), Channel::UserApp),
        );
    }

    #[Test]
    public function the_moment_is_in_the_time_zone_that_the_action_gives(): void
    {
        $block = RequestContext::question(CarbonImmutable::parse('2026-11-30 21:28:00', 'UTC')->setTimezone('Asia/Dubai'), Channel::UserApp);

        $this->assertStringContainsString('Asked on: Tuesday, 1 December 2026, at 01:28, in the time zone of the user: Asia/Dubai.', $block);
    }

    #[Test]
    public function the_role_is_the_role_of_the_app_and_not_of_the_account(): void
    {
        $askedAt = CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Dubai');

        $this->assertStringContainsString("App: the driver app.\nRole of the user: driver.", RequestContext::question($askedAt, Channel::DriverApp));
        $this->assertStringContainsString("App: the user app.\nRole of the user: rider.", RequestContext::question($askedAt, Channel::UserApp));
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

        RequestContext::question(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Dubai'), Channel::AdminPanel);
    }
}
