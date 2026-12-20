<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the number of the output is not below the expected number.
 */
final class AtLeast extends Scorer
{
    protected function compare(mixed $expected, mixed $output): bool
    {
        return is_int($expected) && is_int($output) && $output >= $expected;
    }
}
