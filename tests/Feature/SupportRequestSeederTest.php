<?php

namespace Tests\Feature;

use Database\Seeders\Demo\SupportRequests;
use Database\Seeders\DemoSeeder;
use Database\Seeders\SupportRequestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportRequestSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([DemoSeeder::class, SupportRequestSeeder::class]);
    }

    #[Test]
    public function each_run_writes_the_same_records_and_a_second_run_writes_nothing(): void
    {
        $this->seed(SupportRequestSeeder::class);

        $this->assertSame(24, SupportRequest::query()->count());
        $this->assertSame(19, SupportRequest::query()->whereNotNull('trip_id')->count());
        $this->assertSame(3, SupportRequest::query()->where('channel', Channel::DriverApp)->count());
        $this->assertSame('2026-09-11 15:00:00', DB::table('support_requests')->min('created_at'));
        $this->assertSame('2026-11-30 09:00:00', DB::table('support_requests')->max('created_at'));
    }

    #[Test]
    public function the_trip_of_a_support_request_is_a_trip_of_its_writer(): void
    {
        foreach (SupportRequest::query()->whereNotNull('trip_id')->with('trip')->get() as $supportRequest) {
            $this->assertContains(
                $supportRequest->user_id,
                [$supportRequest->trip?->rider_id, $supportRequest->trip?->driver_id],
                "Support request {$supportRequest->id} names the trip of a different user.",
            );
        }
    }

    #[Test]
    public function a_writer_from_the_driver_app_drove_the_trip(): void
    {
        foreach (SupportRequest::query()->where('channel', Channel::DriverApp)->whereNotNull('trip_id')->with('trip')->get() as $supportRequest) {
            $this->assertSame($supportRequest->user_id, $supportRequest->trip?->driver_id);
        }
    }

    #[Test]
    public function no_support_request_is_longer_than_the_limit_or_sent_before_its_trip(): void
    {
        foreach (SupportRequest::query()->with('trip')->get() as $supportRequest) {
            $this->assertLessThanOrEqual(SupportRequest::MaxBodyLength, mb_strlen($supportRequest->body));

            if ($supportRequest->trip !== null) {
                $this->assertTrue($supportRequest->created_at?->gt($supportRequest->trip->created_at));
            }
        }
    }

    #[Test]
    public function the_draft_set_is_the_first_eight_support_requests(): void
    {
        $draftSet = SupportRequestSeeder::draftSet();

        $this->assertCount(SupportRequests::DraftSetSize, $draftSet);
        $this->assertStringContainsString('Why is the final fare higher than the estimate??', $draftSet->first()->body);
        $this->assertStringContainsString('restaurant near Dubai Mall', $draftSet->last()->body);
    }
}
