<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the number of the output is not above the expected number.
 */
final class AtMost extends Scorer
{
    protected function compare(mixed $expected, mixed $output): bool
    {
        return is_int($expected) && is_int($output) && $output <= $expected;
    }
}
