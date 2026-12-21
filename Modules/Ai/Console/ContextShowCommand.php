<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Ai\Context\ContextRun;
use Modules\Ai\Models\ContextStep;

/**
 * Prints one run that the context inspector recorded: one line for each step, and one table with the estimated
 * input tokens of each part of the context in each step and in the run.
 *
 * The AI provider counts one number of input tokens for each step. The table gives each part its share of that
 * number, in proportion to its characters. So the sum of a column is the real input of the step, and each row is
 * an estimate. Use the table to find the largest part, not to bill a user. With --characters, the table has the
 * characters of each part, the numbers that the inspector measured.
 *
 * The columns Cached and Written are the input tokens that the AI provider read from the prompt cache and wrote to
 * it, as it counted them (ADR 0025). They are parts of Input. A "-" is a step of an AI provider that reports no cache
 * counts. The cache rate of the run is the share of its input tokens that the AI provider read from the cache.
 */
#[Signature('ai:context:show
    {invocation : The id of the run: the invocation id of the response, of the log line, or of an eval case}
    {--characters : Print the characters of each part in place of the estimated tokens}')]
#[Description('Show one run of an agent step by step: the tokens, the time, the tools, and the estimated tokens of each part of the context.')]
class ContextShowCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $id = (string) $this->argument('invocation');
        $rows = Str::isUuid($id) ? ContextStep::query()->where('invocation_id', $id)->get() : collect();

        if ($rows->isEmpty()) {
            $this->error(sprintf('The context inspector has no run with the id %s. The command ai:context:runs lists the newest runs.', $id));

            return self::FAILURE;
        }

        $run = ContextRun::of($rows);
        $first = $run->first();

        $this->line(sprintf(
            'Run %s: %s, user %s, model %s, %s.',
            $id,
            class_basename($first->agent),
            $first->user_id ?? 'none',
            $first->model,
            $first->created_at?->format('Y-m-d H:i:s'),
        ));
        $this->line(sprintf(
            'Steps: %d. Input tokens: %s. Output tokens: %s. Time: %s s.',
            count($run->steps),
            number_format($run->inputTokens()),
            number_format($run->outputTokens()),
            number_format($run->durationMs() / 1000, 1),
        ));
        $this->line(sprintf(
            'Prompt cache: %s input tokens read, %s written. Cache rate: %s.',
            number_format($run->cacheReadTokens()),
            number_format($run->cacheWriteTokens()),
            $run->cacheRate() === null ? '-' : number_format($run->cacheRate() * 100, 1).'%',
        ));

        $this->newLine();
        $this->steps($run);
        $this->newLine();
        $this->parts($run, (bool) $this->option('characters'));

        return self::SUCCESS;
    }

    private function steps(ContextRun $run): void
    {
        $format = '%4s  %-12s  %7s  %7s  %7s  %6s  %6s  %-40s  %s';

        $this->line(sprintf($format, 'Step', 'Finish', 'Input', 'Cached', 'Written', 'Output', 'Time', 'Tools offered', 'Tool calls'));

        foreach ($run->steps as $step) {
            $this->line(sprintf(
                $format,
                $step->step,
                $step->error === null ? ($step->finish_reason ?? '-') : 'ERROR',
                number_format($step->input_tokens),
                $step->cache_read_tokens === null ? '-' : number_format($step->cache_read_tokens),
                $step->cache_write_tokens === null ? '-' : number_format($step->cache_write_tokens),
                number_format($step->output_tokens),
                number_format($step->duration_ms / 1000, 1).' s',
                $step->tools_offered === [] ? '-' : implode(', ', $step->tools_offered),
                $step->error ?? ($step->tool_calls === [] ? '-' : implode(', ', $step->tool_calls)),
            ));
        }
    }

    /**
     * The table of the parts: one row for each part, one column for each step, the run, and the share of the run.
     */
    private function parts(ContextRun $run, bool $characters): void
    {
        $byStep = $characters ? $run->charactersByStep() : $run->estimatedTokensByStep();

        if ($byStep === []) {
            $this->line('No step has a context to measure.');

            return;
        }

        $this->line($characters
            ? 'Characters of each part of the context:'
            : 'Estimated input tokens of each part of the context (the share of each part in the real tokens of the step, from its characters):');

        $numbers = array_map(fn (ContextStep $step): int => $step->step, $run->steps);
        $width = max(26, ...array_map(strlen(...), array_keys($byStep)));
        $format = '%-'.$width.'s'.str_repeat('  %8s', count($numbers)).'  %8s  %6s';

        $this->line(sprintf($format, 'Part', ...[...array_map(fn (int $number): string => 'Step '.$number, $numbers), 'Run', 'Share']));

        $runTotal = array_sum(array_map(array_sum(...), $byStep));
        uasort($byStep, fn (array $a, array $b): int => array_sum($b) <=> array_sum($a));

        foreach ($byStep as $part => $steps) {
            $this->line(sprintf($format, $part, ...[
                ...array_map(number_format(...), array_values($steps)),
                number_format(array_sum($steps)),
                $this->percent(array_sum($steps), $runTotal),
            ]));
        }

        $totals = array_map(fn (int $number): int => array_sum(array_column($byStep, $number)), $numbers);

        $this->line(sprintf($format, 'Total', ...[...array_map(number_format(...), $totals), number_format($runTotal), $this->percent($runTotal, $runTotal)]));

        if (! $characters) {
            $this->newLine();
            $this->line('The total of a step is the real input of the AI provider. Each part is an estimate: --characters prints what was measured.');
        }
    }

    private function percent(int $part, int $total): string
    {
        return $total === 0 ? '-' : number_format($part / $total * 100, 1).'%';
    }
}
