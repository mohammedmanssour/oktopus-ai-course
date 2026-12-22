<?php

namespace Modules\Support\Tests\Unit\Agents;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Ai\Context\RequestStart;
use Modules\Billing\Models\Payment;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Enums\SupportTask;
use Modules\Trips\Models\Trip;
use Modules\Users\Actions\GrantRole;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The prompt cache keeps the start of a request: the tool definitions and the instructions (ADR 0025). Each user of
 * one channel and one task reads the same cache entry, so the start must be the same characters for each user, on
 * each day, and in each request. When it is not, the answers do not change: only the cost goes up, and only the
 * cache rate in the inspector shows it. This test fails first.
 */
class StableRequestStartTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{Channel, SupportTask}>
     */
    public static function channelsAndTasks(): array
    {
        return [
            'user app, answer' => [Channel::UserApp, SupportTask::Answer],
            'user app, draft' => [Channel::UserApp, SupportTask::Draft],
            'driver app, answer' => [Channel::DriverApp, SupportTask::Answer],
            'driver app, draft' => [Channel::DriverApp, SupportTask::Draft],
        ];
    }

    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function the_start_is_the_same_for_two_users_on_two_dates_and_in_two_requests(Channel $channel, SupportTask $task): void
    {
        [$omar, $layla] = User::factory()->count(2)->create();

        Carbon::setTestNow('2026-12-01 10:00:00');
        $first = RequestStart::of(new SupportAgent($omar, $channel, $task));
        $again = RequestStart::of(new SupportAgent($omar, $channel, $task));

        Carbon::setTestNow('2027-03-15 22:45:00');
        $otherUserOtherDay = RequestStart::of(new SupportAgent($layla, $channel, $task));

        $this->assertNotSame('', $first->instructions);
        $this->assertNotSame('[]', $first->toolDefinitions);
        $this->assertSame($first->text(), $again->text());
        $this->assertSame($first->text(), $otherUserOtherDay->text());
    }

    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function the_start_has_no_data_of_the_user_and_no_date(Channel $channel, SupportTask $task): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $user = User::factory()->create(['id' => 987654, 'name' => 'Omar Khalil', 'email' => 'omar.khalil@oktopus.test']);

        $text = RequestStart::of(new SupportAgent($user, $channel, $task))->text();

        foreach (['987654', 'Omar', 'Khalil', 'omar.khalil@oktopus.test', '2026-12-01', '1 December', 'December 1', '10:00'] as $value) {
            $this->assertStringNotContainsString($value, $text, $value);
        }
    }

    /**
     * The user data block is in the prompt, not in the instructions (ADR 0029). A user with an open trip and an
     * unpaid trip reads the same cache entry as a user with neither.
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function the_start_is_the_same_for_a_user_with_an_open_trip_and_an_unpaid_trip_and_a_user_with_neither(Channel $channel, SupportTask $task): void
    {
        $sara = GrantRole::make()->handle(User::factory()->create(), Role::Driver);
        $unpaid = Trip::factory()->for($sara, 'rider')->completed()->create(['id' => 9260]);
        Payment::factory()->for($unpaid)->failed()->create(['amount' => $unpaid->final_fare]);
        Trip::factory()->enRoute()->create(['id' => 9290, 'driver_id' => $sara->id]);
        $layla = User::factory()->create();

        $withState = RequestStart::of(new SupportAgent($sara, $channel, $task))->text();

        $this->assertSame($withState, RequestStart::of(new SupportAgent($layla, $channel, $task))->text());
        $this->assertStringNotContainsString('9260', $withState);
        $this->assertStringNotContainsString('9290', $withState);
    }

    #[Test]
    public function the_tool_definitions_come_before_the_instructions_as_in_the_request(): void
    {
        $start = RequestStart::of(new SupportAgent(User::factory()->make()));

        $this->assertStringStartsWith('[{"name":"LookupTrip"', $start->text());
        $this->assertSame($start->toolDefinitions.PHP_EOL.$start->instructions, $start->text());
    }
}
