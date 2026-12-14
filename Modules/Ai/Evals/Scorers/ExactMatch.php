<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the value of the output is identical to the expected value: the same type and the same value. The
 * boolean false is not the string "false". Two lists are identical only in the same order: Equals compares them
 * without their order.
 */
final class ExactMatch extends Scorer
{
    protected function compare(mixed $expected, mixed $output): bool
    {
        return $expected === $output;
    }
}
