<?php

namespace Modules\Ai\Evals;

use Modules\Ai\Enums\ModelKind;

/**
 * One eval: a dataset of cases with their expected values, and the code that runs one case against the model and
 * scores the result. An eval measures the model. The fast tests prove the code around it.
 *
 * Most evals measure an agent and its instructions, with a text model. An eval can also measure a step with no agent,
 * such as the search of the help articles, with an embedding model. The interface keeps its name: each eval of
 * Oktopus measures a part of an AI feature with a model.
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
     * The version of the settings that the eval measures. For an agent, they are its instructions. For a search,
     * they are its model, its settings, and the texts that it searches. A run stores it in the column
     * instructions_version: a score without the version of what made the results compares with nothing.
     */
    public function instructionsVersion(): string;

    /**
     * The kind of the model of the eval. The command reads the prices of the model in the table of this kind.
     */
    public function modelKind(): ModelKind;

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
