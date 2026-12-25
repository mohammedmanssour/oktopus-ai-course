<?php

namespace Modules\Support\Tools;

use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Modules\Support\Enums\RetrievalMode;
use Modules\Support\Enums\SupportTask;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * The tools of SupportAgent for one channel and one task (ADR 0020). A tool in a set is a permission: it gives the
 * model a way to read data of the user. So this class is the one place that gives a tool to a run, and ToolSetTest
 * holds each set.
 *
 * The channel comes from the credential of the request (ADR 0001), or from the support request that a draft answers.
 * The task comes from the action that builds the agent. The model never selects its set.
 *
 * | Channel    | Task   | Tools                                                                     |
 * |------------|--------|---------------------------------------------------------------------------|
 * | user app   | answer | LookupTrip, ListTrips, LookupPayments, FindHelpArticles                   |
 * | driver app | answer | LookupDrivenTrip, ListDrivenTrips, LookupDriverStatus, FindHelpArticles   |
 * | user app   | draft  | the tools of the rider, LookupRefunds, ListSupportRequests                |
 * | driver app | draft  | the tools of the driver, ListSupportRequests                              |
 *
 * - A user who rides and drives gets the tools of the role of the channel: a rider in the user app, a driver in the
 *   driver app. The credential of the user app cannot read a driven trip in the API, so the agent cannot either.
 * - The two tools of a draft read data that the API gives an admin, not the writer: the refunds and the earlier
 *   support requests. An admin reads a draft before the writer gets it. A direct answer never has them.
 * - The admin panel has no chat, and a draft runs for its writer in the channel of the writer (ADR 0014). So the
 *   admin panel gets no tool, and a run without a user gets no tool.
 * - FindHelpArticles searches the help articles (ADR 0042). It is in each set of a user, after the tools of the role,
 *   when the retrieval mode has the tool (RetrievalMode, ADR 0046). It reads no data of a user: it is built for the
 *   channel, and the channel is its access rule. It gets the TurnChunks of the run, which count its searches and hold their chunks.
 *
 * Each other tool is built for the user (ADR 0014). With `support.tools.deferred_loading`, the two tools of a draft are in
 * one ToolSearch: the model gets a search tool in place of their definitions, and loads a definition when it needs
 * it. The configuration comment has the numbers of the measurement.
 */
final class ToolSet
{
    /**
     * @return list<Tool|ToolSearch>
     */
    public static function for(?User $user, Channel $channel, SupportTask $task, ?TurnChunks $turn = null): array
    {
        if ($user === null || $channel === Channel::AdminPanel) {
            return [];
        }

        // The trip tool and the search tool share the chunks of the run: one budget, and no chunk two times (ADR 0044).
        $turn = RetrievalMode::configured()->hasTool() ? ($turn ?? TurnChunks::none()) : null;

        $role = match ($channel) {
            Channel::UserApp => [new LookupTrip($user, $turn), new ListTrips($user), new LookupPayments($user)],
            Channel::DriverApp => [new LookupDrivenTrip($user), new ListDrivenTrips($user), new LookupDriverStatus($user)],
        };

        if ($turn !== null) {
            $role[] = new FindHelpArticles($channel, $turn);
        }

        $admin = match (true) {
            $task === SupportTask::Answer => [],
            $channel === Channel::UserApp => [new LookupRefunds($user), new ListSupportRequests($user)],
            $channel === Channel::DriverApp => [new ListSupportRequests($user)],
        };

        if ($admin === []) {
            return $role;
        }

        return config('support.tools.deferred_loading')
            ? [...$role, new ToolSearch($admin)]
            : [...$role, ...$admin];
    }
}
