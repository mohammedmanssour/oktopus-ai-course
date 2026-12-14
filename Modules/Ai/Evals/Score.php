<?php

namespace Modules\Ai\Evals;

/**
 * What one scorer gave for one case in one run: the name of the scorer, the value that a human expects, the value
 * in the output of the model, and the result. A scorer makes the score (Scorer::score()).
 */
final class Score
{
    public function __construct(
        public readonly string $name,
        public readonly mixed $expected,
        public readonly mixed $output,
        public readonly bool $passed,
    ) {}
}
