<?php

namespace Modules\Ai\Evals;

/**
 * One eval of an agent: a dataset of cases with their expected values, and the code that runs one case against the
 * model and scores the answer. An eval measures the model. The fast tests prove the code around it.
 *
 * A feature module has its evals in its own Evals folder and registers them in its service provider
 * (EvalRegistry). The command ai:eval runs them.
 */
interface AgentEval
{
    /**
     * The name that ai:eval takes: `triage`.
     */
    public function name(): string;

    public function dataset(): Dataset;

    /**
     * The fields that a case can score, in the sequence of the columns of ai:eval.
     *
     * @return list<string>
     */
    public function fields(): array;

    /**
     * Runs one case against the model and scores the answer. The method throws nothing: an answer that the
     * app cannot use and an error of the AI provider are results also, so the run continues.
     */
    public function run(EvalCase $case, ?string $model): CaseResult;
}
