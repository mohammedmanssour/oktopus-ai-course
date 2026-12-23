<?php

namespace Modules\Ai\Tests\Support;

use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\Check;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;

/**
 * An eval for a test of the eval commands: a dataset with two groups, an embedding model, and no request. Each case
 * gives its own answer and its own input tokens, so a test knows each score and each cost before the run.
 */
final class GroupedEval implements AgentEval
{
    public function name(): string
    {
        return 'grouped';
    }

    public function dataset(): Dataset
    {
        return Dataset::fromFile(module_path('Ai', 'Tests/Fixtures/grouped-dataset.json'));
    }

    public function instructionsVersion(): string
    {
        return 'settings';
    }

    public function modelKind(): ModelKind
    {
        return ModelKind::Embedding;
    }

    public function model(?string $model): string
    {
        return $model ?? 'voyage-4';
    }

    public function fields(): array
    {
        return ['letter'];
    }

    public function run(EvalCase $case, ?string $model): CaseResult
    {
        $answer = (string) $case->input['answer'];

        return CaseResult::scored($case->id, ['letter' => $answer], [Check::equal('letter', $case->expected['letter'], $answer)], (int) $case->input['tokens'], 0);
    }
}
