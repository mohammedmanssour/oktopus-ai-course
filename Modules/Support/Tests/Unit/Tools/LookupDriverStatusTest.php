<?php

namespace Modules\Support\Tests\Unit\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Drivers\Models\DriverStatusChange;
use Modules\Support\Tools\LookupDriverStatus;
use Modules\Support\Tools\Results\DriverStatusHistory;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LookupDriverStatusTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function its_name_is_the_name_of_the_class_and_it_has_no_argument(): void
    {
        $tool = new LookupDriverStatus(User::factory()->make());

        $this->assertSame('LookupDriverStatus', ToolNameResolver::resolve($tool));
        $this->assertSame([], $tool->schema(new JsonSchemaTypeFactory));
        $this->assertStringContainsString('It has no reason for a change', $tool->description());
    }

    #[Test]
    public function it_returns_the_status_now_and_the_newest_changes_in_the_time_zone_of_the_user(): void
    {
        $driver = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $online = DriverStatusChange::factory()->online()->create(['user_id' => $driver->id, 'created_at' => '2026-11-28 06:24:27']);
        $busy = DriverStatusChange::factory()->busy()->after($online)->create(['created_at' => '2026-11-28 10:49:12']);
        DriverStatusChange::factory()->online()->after($busy)->create(['created_at' => '2026-11-28 15:28:19']);

        $result = (new LookupDriverStatus($driver))->handle(new Request([]));

        $this->assertSame(<<<'TEXT'
            Driver status now: online, since 2026-11-28 19:28.
            Times are in the time zone of the user: Asia/Dubai.
            online: the driver waits for trip requests. busy: the driver has a trip. offline: the driver gets no trip requests.
            The history records each status and its time. It does not record the reason of a change.

            Status changes: 3, newest first.
            time | status
            2026-11-28 19:28 | online
            2026-11-28 14:49 | busy
            2026-11-28 10:24 | online
            TEXT, $result);
    }

    #[Test]
    public function a_driver_with_no_change_is_offline(): void
    {
        $result = (new LookupDriverStatus(User::factory()->create(['timezone' => 'Asia/Dubai'])))->handle(new Request([]));

        $this->assertStringStartsWith("Driver status now: offline.\n", $result);
        $this->assertStringEndsWith('Status changes: none. A driver with no change is offline.', $result);
    }

    #[Test]
    public function it_reads_only_the_history_of_the_user(): void
    {
        $driver = User::factory()->create();
        DriverStatusChange::factory()->online()->create(['user_id' => $driver->id]);
        DriverStatusChange::factory()->busy()->create();

        $result = (new LookupDriverStatus($driver))->handle(new Request([]));

        $this->assertStringContainsString('Status changes: 1, newest first.', $result);
        $this->assertStringNotContainsString('busy |', $result);
    }

    #[Test]
    public function a_long_history_gives_the_newest_changes_and_the_count_below_the_maximum_size(): void
    {
        $driver = User::factory()->create(['timezone' => 'Asia/Dubai']);
        $previous = DriverStatusChange::factory()->online()->create(['user_id' => $driver->id, 'created_at' => '2026-11-01 08:00:00']);

        foreach (range(1, DriverStatusHistory::MaxChanges + 4) as $hour) {
            $previous = DriverStatusChange::factory()->state(['status' => $previous->status->value === 'online' ? 'busy' : 'online'])
                ->after($previous)
                ->create(['created_at' => now()->setDate(2026, 11, 1)->setTime(8 + $hour, 0)]);
        }

        $result = (new LookupDriverStatus($driver))->handle(new Request([]));

        $this->assertStringContainsString('Status changes: 15. The 10 newest are below.', $result);
        $this->assertCount(DriverStatusHistory::MaxChanges, array_filter(explode("\n", $result), fn (string $line): bool => str_starts_with($line, '2026-')));
        $this->assertLessThan(LookupDriverStatus::MaxResultCharacters, mb_strlen($result), 'The largest result has '.mb_strlen($result).' characters.');
    }
}
