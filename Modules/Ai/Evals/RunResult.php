<?php

namespace Modules\Ai\Evals;

use Illuminate\Support\Collection;

/**
 * What one run of an eval gave: the eval, one result for each case, and the time of the run. The runner makes it
 * (EvalRunner).
 */
final class RunResult
{
    /** @var Collection<int, CaseResult> in the sequence of the dataset */
    public readonly Collection $results;

    /**
     * @param  iterable<CaseResult>  $results
     * @param  int  $durationMs  the time of the run, in milliseconds
     */
    public function __construct(
        public readonly AgentEval $eval,
        iterable $results,
        public readonly int $durationMs,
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
