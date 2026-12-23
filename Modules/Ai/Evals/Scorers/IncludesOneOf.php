<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the list of the output has one of the expected values or more. The expected value of a case is the
 * list of the accepted values. The score keeps the list of the output, so a failure shows what the model gave.
 */
final class IncludesOneOf extends Scorer
{
    protected function compare(mixed $expected, mixed $output): bool
    {
        return is_array($expected) && is_array($output) && array_intersect($expected, $output) !== [];
    }
}
