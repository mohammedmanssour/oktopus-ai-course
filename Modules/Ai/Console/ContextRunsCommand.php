<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Ai\Context\ContextRun;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Models\ContextStep;

/**
 * Lists the newest runs that the context inspector recorded: one line for each run, with the agent, the tool set,
 * the user of the tools, the steps, the tokens, the time, and the largest part of the context. A run that the client
 * stopped has the steps that ended. ai:context:show prints one run step by step.
 *
 * The tool set of a run is its channel and its task (ADR 0020). After the runs, the command gives one line for each
 * tool set of the listed runs: the mean input tokens of a run, and the mean tokens of the tool definitions in a step.
 * So a change of a tool set shows its cost in each step. The column Cached is the cache rate of a run or of a tool
 * set: the share of the input tokens that the AI provider read from the prompt cache (ADR 0025).
 */
#[Signature('ai:context:runs
    {--last=10 : The number of runs to show, the newest first}
    {--user= : Only the runs of the user with this id}')]
#[Description('Show the newest runs of the agents: the steps, the tokens, the time, and the largest part of the context of each run.')]
class ContextRunsCommand extends Command
{
    private const string Format = '%-36s  %-16s  %-26s  %-18s  %5s  %5s  %8s  %6s  %7s  %7s  %s';

    private const string SetFormat = '%-18s  %4s  %10s  %10s  %6s  %16s';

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

        $this->line(sprintf(self::Format, 'Run', 'Date', 'Agent', 'Tool set', 'User', 'Steps', 'Input', 'Cached', 'Output', 'Time', 'Largest part'));

        $sets = [];

        foreach ($ids as $id) {
            $run = ContextRun::of($rows[$id]);
            $first = $run->first();
            $largest = $run->largestPart();
            $set = self::toolSet($first);
            $sets[$set][] = $run;

            $this->line(sprintf(
                self::Format,
                $id,
                $first->created_at?->format('Y-m-d H:i'),
                class_basename($first->agent),
                $set,
                $first->user_id ?? '-',
                count($run->steps).($run->failedSteps() > 0 ? '!' : ''),
                number_format($run->inputTokens()),
                $run->cacheRate() === null ? '-' : number_format($run->cacheRate() * 100, 1).'%',
                number_format($run->outputTokens()),
                number_format($run->durationMs() / 1000, 1).' s',
                $largest === null ? '-' : sprintf('%s (%s%%)', $largest['part'], number_format($largest['share'] * 100, 1)),
            ));
        }

        $this->newLine();
        $this->line('A ! after the steps marks a run with a failed step. The parts are estimates: read one run with ai:context:show.');

        $this->newLine();
        $this->line('The tool sets of these runs:');
        $this->line(sprintf(self::SetFormat, 'Tool set', 'Runs', 'Steps', 'Input', 'Cached', 'Tool definitions'));

        ksort($sets);

        foreach ($sets as $set => $runs) {
            $steps = array_sum(array_map(fn (ContextRun $run): int => count($run->steps), $runs));
            $input = array_sum(array_map(fn (ContextRun $run): int => $run->inputTokens(), $runs));
            $read = array_sum(array_map(fn (ContextRun $run): int => $run->cacheReadTokens(), $runs));
            $definitions = array_sum(array_map(fn (ContextRun $run): int => $run->estimatedTokensByPart()[ContextSizes::ToolDefinitions] ?? 0, $runs));

            $this->line(sprintf(
                self::SetFormat,
                $set,
                count($runs),
                number_format($steps / count($runs), 1),
                number_format(intdiv($input, count($runs))),
                $input === 0 ? '-' : number_format($read / $input * 100, 1).'%',
                number_format(intdiv($definitions, max(1, $steps))),
            ));
        }

        $this->line('Steps and input are the mean of a run. Cached is the cache rate of the tool set. Tool definitions is the mean estimate of a step.');

        return self::SUCCESS;
    }

    /**
     * The tool set of a run: its channel and its task, "user-app/answer"; "-" for an agent without them.
     */
    private static function toolSet(ContextStep $step): string
    {
        return $step->channel === null && $step->task === null ? '-' : ($step->channel ?? '-').'/'.($step->task ?? '-');
    }
}
