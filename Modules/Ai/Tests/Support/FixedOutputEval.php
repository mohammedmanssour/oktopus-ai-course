<?php

namespace Modules\Ai\Tests\Support;

use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\ExactMatch;

/**
 * An eval for the tests of the runner. Its task answers from a fixed table, by the id of the case: a wrong
 * priority for `a`, a correct answer for `b`, an answer that is not valid for `c`, an answer with tokens of the
 * prompt cache for `cached`, and an error for each other case. It records the text and the model of each task, so a test reads what the runner gave it.
 */
final class FixedOutputEval implements AgentEval
{
    /** @var list<string> */
    public array $texts = [];

    /** @var list<?string> */
    public array $models = [];

    /**
     * @param  int  $sleepMs  the time that each task takes, for a test of the durations
     */
    public function __construct(
        private readonly string $file,
        private readonly int $sleepMs = 0,
    ) {}

    public static function name(): string
    {
        return 'fixed';
    }

    public function dataset(): Dataset
    {
        return Dataset::fromFile($this->file);
    }

    public function instructionsVersion(): string
    {
        return 'a1b2c3d4';
    }

    public function modelKind(): ModelKind
    {
        return ModelKind::Text;
    }

    public function model(?string $model): string
    {
        return $model ?? 'claude-sonnet-5-5';
    }

    public function task(EvalCase $case, ?string $model): Output
    {
        $this->texts[] = (string) $case->input['text'];
        $this->models[] = $model;

        usleep($this->sleepMs * 1000);

        return match ($case->id) {
            'a' => Output::of(['priority' => 'normal', 'amounts' => [1200, 500], 'summary' => 'A summary.'], 100, 10),
            'b' => Output::of(['priority' => 'normal', 'amounts' => []], 100, 10),
            'c' => Output::notValid('not_valid (summary)', 100, 300),
            'cached' => Output::of(['priority' => 'low', 'amounts' => []], 5915, 122, cacheReadTokens: 4954, cacheWriteTokens: 959),
            default => Output::error('The assistant did not answer in time. Try again.'),
        };
    }

    public function scorers(): array
    {
        return [ExactMatch::field('priority'), Equals::field('amounts')];
    }
}
