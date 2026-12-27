<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Evals\HasMetrics;
use Modules\Ai\Models\EvalCaseResult;
use Modules\Ai\Models\EvalRun;

/**
 * Compares two stored runs of one eval, case by case: the status, the input tokens, and the steps of each case,
 * with the sums. The first run is the base, and the second run is the change.
 *
 * It ends with one verdict line, and it returns a failure code when a case that passed in the base fails in the
 * change, or when the change has a provider error: a case without an answer decides nothing. This is the rule of
 * a change that makes the context smaller: the tokens can go down, and the score must not.
 *
 * A change can also make the same tokens cheaper: with the prompt cache, the input tokens stay, and the cost goes
 * down (ADR 0025). So each run line has its cost and its cache rate, and the verdict gives the change of the cost.
 *
 * An eval with metrics (HasMetrics) gets one more table: each metric of each group, in the two runs. The verdict does not
 * read it. A case can pass in the two runs and have a worse rank, and only this table shows it.
 */
#[Signature('ai:eval:compare
    {base : The id of the run before the change}
    {change : The id of the run after the change}')]
#[Description('Compare two runs of one eval case by case: the status, the input tokens, and the steps. Fails when a case that passed now fails.')]
class EvalCompareCommand extends Command
{
    public function __construct(private readonly EvalRegistry $evals)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $base = $this->findRun((string) $this->argument('base'));
        $change = $this->findRun((string) $this->argument('change'));

        if ($base === null || $change === null) {
            return self::FAILURE;
        }

        if ($base->eval !== $change->eval) {
            $this->error(sprintf('Run %d is a run of %s, and run %d is a run of %s. Compare two runs of one eval.', $base->id, $base->eval, $change->id, $change->eval));

            return self::FAILURE;
        }

        $this->line(sprintf('Run %d and run %d of the eval %s.', $base->id, $change->id, $base->eval));
        $this->describe($base);
        $this->describe($change);

        if ($base->dataset_version !== $change->dataset_version) {
            $this->line('The datasets are different versions. A case that is only in one run has a "-" in the other.');
        }

        $baseCases = $base->caseResults()->get()->keyBy('case_id');
        $changeCases = $change->caseResults()->get()->keyBy('case_id');
        $ids = $baseCases->keys()->merge($changeCases->keys())->unique()->values();

        $this->newLine();
        $this->caseTable($base, $change, $ids, $baseCases, $changeCases);
        $this->metricTable($base, $change, $baseCases, $changeCases);

        $regressions = $ids->filter(fn (string $id): bool => $baseCases->get($id)?->status === EvalCaseStatus::Passed
            && in_array($changeCases->get($id)?->status, [EvalCaseStatus::Failed, EvalCaseStatus::NotValid], true))->values();
        $errors = $changeCases->filter(fn (EvalCaseResult $case): bool => $case->status === EvalCaseStatus::Error)->keys();

        $this->newLine();
        $this->line($this->verdict($base, $change, $regressions, $errors));

        return $regressions->isEmpty() && $errors->isEmpty() ? self::SUCCESS : self::FAILURE;
    }

    private function findRun(string $id): ?EvalRun
    {
        $run = ctype_digit($id) ? EvalRun::query()->find((int) $id) : null;

        if ($run === null) {
            $this->error(sprintf('No run has the id %s. The command ai:eval:runs lists the runs of an eval.', $id));
        }

        return $run;
    }

    private function describe(EvalRun $run): void
    {
        $this->line(sprintf(
            'Run %d: %s, instructions %s, dataset %s, model %s, cost %s, cache rate %s.%s',
            $run->id,
            $run->created_at?->format('Y-m-d H:i'),
            $run->instructions_version,
            $run->dataset_version,
            $run->model,
            $run->cost_usd === null ? 'unknown' : '$'.number_format($run->cost_usd, 4),
            $run->cache_read_tokens === null || $run->input_tokens === 0 ? '-' : number_format($run->cache_read_tokens / $run->input_tokens * 100, 1).'%',
            $run->note === null ? '' : ' Note: '.$run->note,
        ));
    }

    /**
     * @param  Collection<int, string>  $ids
     * @param  Collection<string, EvalCaseResult>  $baseCases
     * @param  Collection<string, EvalCaseResult>  $changeCases
     */
    private function caseTable(EvalRun $base, EvalRun $change, Collection $ids, Collection $baseCases, Collection $changeCases): void
    {
        $format = '%-30s  %-9s  %-9s  %9s  %9s  %7s  %5s  %5s';
        $a = (string) $base->id;
        $b = (string) $change->id;

        $this->line(sprintf($format, 'Case', 'Run '.$a, 'Run '.$b, 'Input '.$a, 'Input '.$b, 'Change', 'Steps', 'Steps'));

        foreach ($ids as $id) {
            $before = $baseCases->get($id);
            $after = $changeCases->get($id);

            $this->line(sprintf(
                $format,
                $id,
                $this->status($before),
                $this->status($after),
                $before === null ? '-' : number_format($before->input_tokens),
                $after === null ? '-' : number_format($after->input_tokens),
                $before === null || $after === null ? '-' : $this->change($before->input_tokens, $after->input_tokens),
                $before === null ? '-' : ($before->steps ?? '-'),
                $after === null ? '-' : ($after->steps ?? '-'),
            ));
        }

        $this->line(sprintf(
            $format,
            'Total',
            sprintf('%d/%d', $base->passed, $base->answered),
            sprintf('%d/%d', $change->passed, $change->answered),
            number_format($base->input_tokens),
            number_format($change->input_tokens),
            $this->change($base->input_tokens, $change->input_tokens),
            '',
            '',
        ));
    }

    /**
     * One line for each metric of each group, when the eval has metrics. A group with no case for a metric in the two runs
     * has no line. A run of one group compares with a run of the complete dataset: each line covers one group only.
     *
     * @param  Collection<string, EvalCaseResult>  $baseCases
     * @param  Collection<string, EvalCaseResult>  $changeCases
     */
    private function metricTable(EvalRun $base, EvalRun $change, Collection $baseCases, Collection $changeCases): void
    {
        $eval = $this->evals->find($base->eval);

        if (! $eval instanceof HasMetrics) {
            return;
        }

        $format = '%-12s  %-14s  %-16s  %-16s';
        $lines = [];

        foreach ($baseCases->concat($changeCases)->map(fn (EvalCaseResult $case): ?string => $case->group)->unique() as $group) {
            [$before, $after] = array_map(
                fn (Collection $cases): array => $eval->metrics(array_values($cases->filter(fn (EvalCaseResult $case): bool => $case->group === $group)->map(fn (EvalCaseResult $case): ?array => $case->answer)->all())),
                [$baseCases, $changeCases],
            );

            foreach ($before as $index => $metric) {
                if ($metric->cases + $after[$index]->cases > 0) {
                    $lines[] = sprintf($format, $group ?? '-', $metric->name, $metric->text(), $after[$index]->text());
                }
            }
        }

        if ($lines !== []) {
            $this->newLine();
            $this->line(sprintf($format, 'Group', 'Metric', "Run {$base->id}", "Run {$change->id}"));
            array_map($this->line(...), $lines);
        }
    }

    /**
     * @param  Collection<int, string>  $regressions
     * @param  Collection<int, string>  $errors
     */
    private function verdict(EvalRun $base, EvalRun $change, Collection $regressions, Collection $errors): string
    {
        $tokens = sprintf('The input tokens changed by %s.', $this->change($base->input_tokens, $change->input_tokens));

        if ($base->cost_usd !== null && $change->cost_usd !== null) {
            $tokens .= sprintf(' The cost changed by %s.', $this->change((int) round($base->cost_usd * 1_000_000), (int) round($change->cost_usd * 1_000_000)));
        }

        if ($regressions->isNotEmpty()) {
            return sprintf(
                'Verdict: %d %s that passed in run %d %s in run %d: %s. %s',
                $regressions->count(),
                $regressions->count() === 1 ? 'case' : 'cases',
                $base->id,
                $regressions->count() === 1 ? 'fails' : 'fail',
                $change->id,
                $regressions->implode(', '),
                $tokens,
            );
        }

        if ($errors->isNotEmpty()) {
            return sprintf('Verdict: run %d has provider errors in %s. A case without an answer decides nothing: run it again. %s', $change->id, $errors->implode(', '), $tokens);
        }

        return sprintf('Verdict: no case that passed in run %d fails in run %d. %s', $base->id, $change->id, $tokens);
    }

    private function status(?EvalCaseResult $case): string
    {
        return match ($case?->status) {
            null => '-',
            EvalCaseStatus::Passed => 'ok',
            EvalCaseStatus::Failed => 'FAIL',
            EvalCaseStatus::NotValid => 'NOT VALID',
            EvalCaseStatus::Error => 'ERROR',
        };
    }

    private function change(int $before, int $after): string
    {
        if ($before === 0) {
            return '-';
        }

        $change = ($after - $before) / $before * 100;

        return ($change > 0 ? '+' : '').number_format($change, 1).'%';
    }
}
