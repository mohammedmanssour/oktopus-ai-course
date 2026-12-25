<?php

namespace Modules\Support\Tests\Unit\Tools;

use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Support\Enums\SupportTask;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Tools\FindHelpArticles;
use Modules\Support\Tools\LookupTrip;
use Modules\Support\Tools\ToolSet;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\TestCase;

/**
 * A tool in a set is a permission (ADR 0020). Each set is written here by name, so a new tool in a set is a change of
 * this test, with its own review.
 */
class ToolSetTest extends TestCase
{
    /**
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('setsProvider')]
    public function each_channel_and_task_has_its_exact_tools(Channel $channel, SupportTask $task, array $expected): void
    {
        config(['support.tools.deferred_loading' => false]);

        $this->assertSame($expected, $this->names(ToolSet::for(User::factory()->make(), $channel, $task)));
    }

    /**
     * @return array<string, array{Channel, SupportTask, list<string>}>
     */
    public static function setsProvider(): array
    {
        return [
            'User app, answer' => [Channel::UserApp, SupportTask::Answer, ['LookupTrip', 'ListTrips', 'LookupPayments', 'FindHelpArticles']],
            'Driver app, answer' => [Channel::DriverApp, SupportTask::Answer, ['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus', 'FindHelpArticles']],
            'User app, draft' => [Channel::UserApp, SupportTask::Draft, ['LookupTrip', 'ListTrips', 'LookupPayments', 'FindHelpArticles', 'LookupRefunds', 'ListSupportRequests']],
            'Driver app, draft' => [Channel::DriverApp, SupportTask::Draft, ['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus', 'FindHelpArticles', 'ListSupportRequests']],
            'Admin panel, answer' => [Channel::AdminPanel, SupportTask::Answer, []],
            'Admin panel, draft' => [Channel::AdminPanel, SupportTask::Draft, []],
        ];
    }

    #[Test]
    public function no_set_of_the_user_app_has_a_tool_of_a_driver_and_no_set_of_the_driver_app_has_a_tool_of_a_rider(): void
    {
        config(['support.tools.deferred_loading' => false]);
        $user = User::factory()->make();

        foreach (SupportTask::cases() as $task) {
            $this->assertSame([], array_intersect($this->names(ToolSet::for($user, Channel::UserApp, $task)), ['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus']));
            $this->assertSame([], array_intersect($this->names(ToolSet::for($user, Channel::DriverApp, $task)), ['LookupTrip', 'ListTrips', 'LookupPayments', 'LookupRefunds']));
        }
    }

    #[Test]
    public function no_direct_answer_has_the_tools_of_an_admin_also_with_deferred_loading(): void
    {
        $user = User::factory()->make();

        foreach ([false, true] as $deferred) {
            config(['support.tools.deferred_loading' => $deferred]);

            foreach ([Channel::UserApp, Channel::DriverApp] as $channel) {
                $tools = ToolSet::for($user, $channel, SupportTask::Answer);

                $this->assertSame([], array_intersect($this->names($tools), ['LookupRefunds', 'ListSupportRequests']), $channel->value);
                $this->assertSame([], array_filter($tools, fn (object $tool): bool => $tool instanceof ToolSearch), $channel->value);
            }
        }
    }

    #[Test]
    public function without_a_user_each_set_is_empty(): void
    {
        foreach (Channel::cases() as $channel) {
            foreach (SupportTask::cases() as $task) {
                $this->assertSame([], ToolSet::for(null, $channel, $task));
            }
        }
    }

    #[Test]
    public function each_tool_is_built_for_the_user(): void
    {
        config(['support.tools.deferred_loading' => true]);
        $user = User::factory()->make();

        foreach ([Channel::UserApp, Channel::DriverApp] as $channel) {
            foreach (SupportTask::cases() as $task) {
                foreach ($this->tools(ToolSet::for($user, $channel, $task)) as $tool) {
                    if ($tool instanceof FindHelpArticles) {
                        continue;
                    }

                    $this->assertSame($user, (new ReflectionProperty($tool, 'user'))->getValue($tool), class_basename($tool));
                }
            }
        }
    }

    /**
     * The search tool reads no data of a user. Its access rule is the audience of the channel, so it is built for the
     * channel of the set (ADR 0042), with the chunks of the run.
     */
    #[Test]
    public function the_search_tool_is_built_for_the_channel_of_the_set_and_the_chunks_of_the_run(): void
    {
        $user = User::factory()->make();
        $turn = TurnChunks::none();

        foreach ([Channel::UserApp, Channel::DriverApp] as $channel) {
            foreach (SupportTask::cases() as $task) {
                $search = array_values(array_filter(ToolSet::for($user, $channel, $task, $turn), fn (object $tool): bool => $tool instanceof FindHelpArticles));

                $this->assertCount(1, $search, "{$channel->value}, {$task->value}");
                $this->assertSame($channel, (new ReflectionProperty($search[0], 'channel'))->getValue($search[0]));
                $this->assertSame($turn, (new ReflectionProperty($search[0], 'turn'))->getValue($search[0]));
            }
        }
    }

    /**
     * The trip tool of a rider puts chunks in its result (ADR 0044). It must count them in the same object as the
     * search tool: one budget for the turn, and no chunk two times. With the search tool off, it gives the trip only.
     */
    #[Test]
    public function the_trip_tool_of_a_rider_shares_the_chunks_of_the_run_with_the_search_tool(): void
    {
        $user = User::factory()->make();
        $turnOf = fn (object $tool): ?TurnChunks => (new ReflectionProperty($tool, 'turn'))->getValue($tool);

        foreach ([TurnChunks::none(), null] as $turn) {
            $set = ToolSet::for($user, Channel::UserApp, SupportTask::Answer, $turn);

            $this->assertInstanceOf(LookupTrip::class, $set[0]);
            $this->assertInstanceOf(TurnChunks::class, $turnOf($set[0]));
            $this->assertSame($turnOf($set[3]), $turnOf($set[0]));
            $this->assertSame($turn ?? $turnOf($set[0]), $turnOf($set[0]));
        }

        config(['support.articles.mode' => 'block']);

        $this->assertNull($turnOf(ToolSet::for($user, Channel::UserApp, SupportTask::Answer, TurnChunks::none())[0]));
    }

    /**
     * With the mode `tool`, the search tool is the only way to a help article. So each set of a user must have it.
     */
    #[Test]
    public function with_the_mode_tool_each_set_of_a_user_has_the_search_tool(): void
    {
        config(['support.articles.mode' => 'tool']);
        $user = User::factory()->make();

        foreach ([Channel::UserApp, Channel::DriverApp] as $channel) {
            foreach (SupportTask::cases() as $task) {
                $this->assertContains('FindHelpArticles', $this->names(ToolSet::for($user, $channel, $task)));
            }
        }
    }

    #[Test]
    public function with_the_mode_block_no_set_has_the_search_tool(): void
    {
        config(['support.articles.mode' => 'block', 'support.tools.deferred_loading' => false]);
        $user = User::factory()->make();

        $this->assertSame(['LookupTrip', 'ListTrips', 'LookupPayments'], $this->names(ToolSet::for($user, Channel::UserApp, SupportTask::Answer)));
        $this->assertSame(['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus', 'ListSupportRequests'], $this->names(ToolSet::for($user, Channel::DriverApp, SupportTask::Draft)));
    }

    #[Test]
    public function with_deferred_loading_the_tools_of_an_admin_are_in_one_tool_search_after_the_tools_of_the_role(): void
    {
        config(['support.tools.deferred_loading' => true]);
        $user = User::factory()->make();

        $riderDraft = ToolSet::for($user, Channel::UserApp, SupportTask::Draft);
        $driverDraft = ToolSet::for($user, Channel::DriverApp, SupportTask::Draft);

        $this->assertCount(5, $riderDraft);
        $this->assertInstanceOf(ToolSearch::class, $riderDraft[4]);
        $this->assertSame(['LookupRefunds', 'ListSupportRequests'], $this->names($riderDraft[4]->tools));
        $this->assertSame(['LookupTrip', 'ListTrips', 'LookupPayments', 'FindHelpArticles', 'LookupRefunds', 'ListSupportRequests'], $this->names($riderDraft));

        $this->assertCount(5, $driverDraft);
        $this->assertInstanceOf(ToolSearch::class, $driverDraft[4]);
        $this->assertSame(['ListSupportRequests'], $this->names($driverDraft[4]->tools));
    }

    /**
     * The tools of a set, with the tools in a ToolSearch in its place.
     *
     * @param  array<Tool|ToolSearch>  $set
     * @return list<Tool>
     */
    private function tools(array $set): array
    {
        $tools = [];

        foreach ($set as $tool) {
            array_push($tools, ...($tool instanceof ToolSearch ? $tool->tools : [$tool]));
        }

        return $tools;
    }

    /**
     * @param  array<Tool|ToolSearch>  $set
     * @return list<string>
     */
    private function names(array $set): array
    {
        return array_map(ToolNameResolver::resolve(...), $this->tools($set));
    }
}
