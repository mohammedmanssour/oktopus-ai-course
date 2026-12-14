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
     * The version of the instructions of the agent that the eval measures. A run stores it: a score without
     * the version of the instructions that wrote the answers compares with nothing.
     */
    public function instructionsVersion(): string;

    /**
     * The model that answers the cases of a run: the model of the option, or without it the model of the
     * feature in its configuration, or without that the default model of the AI provider. A run stores the
     * name before the first request.
     */
    public function model(?string $model): string;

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
