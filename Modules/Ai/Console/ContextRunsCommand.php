<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Ai\Context\ContextRun;
use Modules\Ai\Models\ContextStep;

/**
 * Lists the newest runs that the context inspector recorded: one line for each run, with the agent, the user of
 * the tools, the steps, the tokens, the time, and the largest part of the context. A run that the client stopped
 * has the steps that ended. ai:context:show prints one run step by step.
 */
#[Signature('ai:context:runs
    {--last=10 : The number of runs to show, the newest first}
    {--user= : Only the runs of the user with this id}')]
#[Description('Show the newest runs of the agents: the steps, the tokens, the time, and the largest part of the context of each run.')]
class ContextRunsCommand extends Command
{
    private const string Format = '%-36s  %-16s  %-26s  %5s  %5s  %8s  %7s  %7s  %s';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $last = $this->option('last');

        if (! ctype_digit((string) $last) || (int) $last === 0) {
            $this->error('The number of runs must be a number above zero.');

            return self::FAILURE;
        }

        $user = $this->option('user');

        if ($user !== null && (! ctype_digit((string) $user) || (int) $user === 0)) {
            $this->error('The user must be the id of a user: a number above zero.');

            return self::FAILURE;
        }

        $ids = ContextStep::query()
            ->when($user !== null, fn ($query) => $query->where('user_id', (int) $user))
            ->groupBy('invocation_id')
            ->orderByDesc(DB::raw('min(created_at)'))
            ->orderByDesc(DB::raw('min(id)'))
            ->limit((int) $last)
            ->pluck('invocation_id');

        if ($ids->isEmpty()) {
            $this->info('The context inspector has no run. Each step of an agent adds a row when the inspector is on (inspector.enabled).');

            return self::SUCCESS;
        }

        $rows = ContextStep::query()->whereIn('invocation_id', $ids)->get()->groupBy('invocation_id');

        $this->line(sprintf(self::Format, 'Run', 'Date', 'Agent', 'User', 'Steps', 'Input', 'Output', 'Time', 'Largest part'));

        foreach ($ids as $id) {
            $run = ContextRun::of($rows[$id]);
            $first = $run->first();
            $largest = $run->largestPart();

            $this->line(sprintf(
                self::Format,
                $id,
                $first->created_at?->format('Y-m-d H:i'),
                class_basename($first->agent),
                $first->user_id ?? '-',
                count($run->steps).($run->failedSteps() > 0 ? '!' : ''),
                number_format($run->inputTokens()),
                number_format($run->outputTokens()),
                number_format($run->durationMs() / 1000, 1).' s',
                $largest === null ? '-' : sprintf('%s (%s%%)', $largest['part'], number_format($largest['share'] * 100, 1)),
            ));
        }

        $this->newLine();
        $this->line('A ! after the steps marks a run with a failed step. The parts are estimates: read one run with ai:context:show.');

        return self::SUCCESS;
    }
}
