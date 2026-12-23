<?php

namespace Modules\Ai\Evals;

use Illuminate\Support\Collection;
use Modules\Ai\Enums\CaseStatus;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Support\Pricing;

/**
 * Runs an eval: it gives each case to the task of the eval, it gives an accepted output to each scorer, and it
 * makes one result for each case, with the time and the cost of its request. It adds the cost of each case, and
 * it stops before the next request when the sum reaches the cost limit of the run.
 *
 * prepare() gives a PendingRun, which holds the settings of one run: the model, the limit, the cost limit, and
 * what to call before and after each case. The runner holds no setting, so one run changes nothing for the next run.
 *
 *     $run = $runner->prepare(new TriageEval)->usingModel('claude-haiku-5-5')->limit(5)->run();
 */
final class EvalRunner
{
    public function __construct(private readonly Pricing $pricing) {}

    public function prepare(AgentEval $eval): PendingRun
    {
        return new PendingRun($this, $eval);
    }

    /**
     * Runs the cases of a pending run, one after the other. PendingRun::run() calls it. A run that reaches its
     * cost limit has the status StoppedAtLimit, and its results are the cases that ran.
     */
    public function run(PendingRun $run): RunResult
    {
        $started = microtime(true);
        $model = $run->eval->model($run->model());

        $results = new Collection;
        $costUsd = 0.0;
        $status = EvalRunStatus::Completed;

        foreach ($run->cases() as $case) {
            if ($run->reachedMaxCost($costUsd)) {
                $status = EvalRunStatus::StoppedAtLimit;

                break;
            }

            $run->caseStarts($case);

            $result = $this->runCase($run->eval, $case, $model);
            $results->push($result);
            $costUsd += $result->costUsd;

            $run->caseEnds($result);
        }

        return new RunResult($run->eval, $model, $results, $this->millisecondsSince($started), $status);
    }

    /**
     * One case: the task gives the output, and each scorer scores an accepted output. An output that is not
     * valid and an error have nothing to score. The cost comes from the tokens of the output and the prices of
     * the model, in the table of the kind of its model: an answer that is not valid costs money also, and an error
     * costs nothing. A token that the AI provider read from the prompt cache or wrote to it has its own price
     * (Pricing::costFor()).
     */
    public function runCase(AgentEval $eval, EvalCase $case, string $model): CaseResult
    {
        $started = microtime(true);
        $output = $eval->task($case, $model);
        $durationMs = $this->millisecondsSince($started);
        $costUsd = $this->pricing->costFor($eval->modelKind(), $model, $output->inputTokens, $output->outputTokens, $output->cacheReadTokens, $output->cacheWriteTokens);

        if ($output->status !== CaseStatus::Accepted) {
            return new CaseResult($case, $output, durationMs: $durationMs, costUsd: $costUsd);
        }

        return new CaseResult($case, $output, Collection::make($eval->scorers())
            ->map(fn (Scorer $scorer): ?Score => $scorer->score($output->value ?? [], $case->expected))
            ->filter(), $durationMs, $costUsd);
    }

    private function millisecondsSince(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
