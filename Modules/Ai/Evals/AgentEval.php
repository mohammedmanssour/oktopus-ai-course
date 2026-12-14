<?php

namespace Modules\Ai\Evals;

/**
 * One eval of an agent. It has three parts: a dataset of cases with their expected values, a task that runs one
 * case against the model, and the scorers that compare the output of the task with the expected values. An eval
 * measures the model. The fast tests prove the code around it.
 *
 * The eval says what to run and how to score it. The runner does the rest: it runs each case, and it makes the
 * results (EvalRunner).
 *
 * A feature module has its evals in its own Evals folder and registers them in its service provider
 * (EvalRegistry). The command ai:eval runs them.
 */
interface AgentEval
{
    /**
     * The name that ai:eval takes: `triage`. The method is static, so the registry reads the name of an eval
     * and does not build it.
     */
    public static function name(): string;

    public function dataset(): Dataset;

    /**
     * Runs one case against the model, and gives the output. The method throws nothing: an answer that the app
     * cannot use and an error of the AI provider are outputs also, so the run continues.
     */
    public function task(EvalCase $case, ?string $model): Output;

    /**
     * One scorer for each field that the eval scores, in the sequence of the columns of ai:eval.
     *
     * @return list<Scorer>
     */
    public function scorers(): array;
}
