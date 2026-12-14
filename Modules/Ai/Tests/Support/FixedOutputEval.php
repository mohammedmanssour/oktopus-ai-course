<?php

namespace Modules\Ai\Tests\Support;

use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\ExactMatch;

/**
 * An eval for the tests of the runner. Its task answers from a fixed table, by the id of the case: a wrong
 * priority for `a`, a correct answer for `b`, an answer that is not valid for `c`, and an error for each other
 * case. It records the text and the model of each task, so a test reads what the runner gave it.
 */
final class FixedOutputEval implements AgentEval
{
    /** @var list<string> */
    public array $texts = [];

    /** @var list<?string> */
    public array $models = [];

    public function __construct(private readonly string $file) {}

    public static function name(): string
    {
        return 'fixed';
    }

    public function dataset(): Dataset
    {
        return Dataset::fromFile($this->file);
    }

    public function task(EvalCase $case, ?string $model): Output
    {
        $this->texts[] = (string) $case->input['text'];
        $this->models[] = $model;

        return match ($case->id) {
            'a' => Output::of(['priority' => 'normal', 'amounts' => [1200, 500], 'summary' => 'A summary.'], 100, 10),
            'b' => Output::of(['priority' => 'normal', 'amounts' => []], 100, 10),
            'c' => Output::notValid('not_valid (summary)', 100, 300),
            default => Output::error('The assistant did not answer in time. Try again.'),
        };
    }

    public function scorers(): array
    {
        return [ExactMatch::field('priority'), Equals::field('amounts')];
    }
}
