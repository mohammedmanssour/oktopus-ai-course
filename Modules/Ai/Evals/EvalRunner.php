<?php

namespace Modules\Ai\Evals;

use Illuminate\Support\Collection;
use Modules\Ai\Enums\CaseStatus;

/**
 * Runs an eval: it gives each case to the task of the eval, it gives an accepted output to each scorer, and it
 * makes one result for each case, with the time of its request.
 *
 * prepare() gives a PendingRun, which holds the settings of one run: the model, the limit, and what to call
 * before and after each case. The runner holds no setting, so one run changes nothing for the next run.
 *
 *     $run = $runner->prepare(new TriageEval)->usingModel('claude-haiku-5-5')->limit(5)->run();
 */
final class EvalRunner
{
    public function prepare(AgentEval $eval): PendingRun
    {
        return new PendingRun($this, $eval);
    }

    /**
     * Runs the cases of a pending run, one after the other. PendingRun::run() calls it.
     */
    public function run(PendingRun $run): RunResult
    {
        $started = microtime(true);
        $model = $run->eval->model($run->model());

        $results = $run->cases()->map(function (EvalCase $case) use ($run, $model): CaseResult {
            $run->caseStarts($case);

            $result = $this->runCase($run->eval, $case, $model);

            $run->caseEnds($result);

            return $result;
        });

        return new RunResult($run->eval, $model, $results, $this->millisecondsSince($started));
    }

    /**
     * One case: the task gives the output, and each scorer scores an accepted output. An output that is not
     * valid and an error have nothing to score.
     */
    public function runCase(AgentEval $eval, EvalCase $case, string $model): CaseResult
    {
        $started = microtime(true);
        $output = $eval->task($case, $model);
        $durationMs = $this->millisecondsSince($started);

        if ($output->status !== CaseStatus::Accepted) {
            return new CaseResult($case, $output, durationMs: $durationMs);
        }

        return new CaseResult($case, $output, Collection::make($eval->scorers())
            ->map(fn (Scorer $scorer): ?Score => $scorer->score($output->value ?? [], $case->expected))
            ->filter(), $durationMs);
    }

    private function millisecondsSince(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
