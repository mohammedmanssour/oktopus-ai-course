<?php

namespace Modules\Ai\Evals;

use Illuminate\Support\Collection;
use Modules\Ai\Enums\EvalRunStatus;

/**
 * What one run of an eval gave: the eval, the model that answered, one result for each case that ran, the time of
 * the run, and how the run ended. The runner makes it (EvalRunner), and StoreEvalRun stores it.
 */
final class RunResult
{
    /** @var Collection<int, CaseResult> in the sequence of the dataset */
    public readonly Collection $results;

    /**
     * @param  string  $model  the model that answered the cases (AgentEval::model())
     * @param  iterable<CaseResult>  $results
     * @param  int  $durationMs  the time of the run, in milliseconds
     * @param  EvalRunStatus  $status  StoppedAtLimit when the run reached its cost limit before the last case
     */
    public function __construct(
        public readonly AgentEval $eval,
        public readonly string $model,
        iterable $results,
        public readonly int $durationMs,
        public readonly EvalRunStatus $status = EvalRunStatus::Completed,
    ) {
        $this->results = Collection::make($results)->values();
    }

    /**
     * The result of one case, by the id of the case. Null when the run does not have the case.
     */
    public function result(string $caseId): ?CaseResult
    {
        return $this->results->first(fn (CaseResult $result): bool => $result->case->id === $caseId);
    }

    public function summary(): RunSummary
    {
        return new RunSummary($this->eval->scorers(), $this->results);
    }
}
