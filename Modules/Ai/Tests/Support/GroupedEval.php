<?php

namespace Modules\Ai\Tests\Support;

use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Scorers\ExactMatch;

/**
 * An eval for a test of the eval commands: a dataset with two groups, an embedding model, and no request. Each case
 * gives its own answer and its own input tokens, so a test knows each score and each cost before the run.
 */
final class GroupedEval implements AgentEval
{
    public static function name(): string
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

    public function task(EvalCase $case, ?string $model): Output
    {
        return Output::of(['letter' => (string) $case->input['answer']], (int) $case->input['tokens'], 0);
    }

    public function scorers(): array
    {
        return [ExactMatch::field('letter')];
    }
}
