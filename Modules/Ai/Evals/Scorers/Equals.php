<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the output has the same values as the expected value. Two lists are equal when they have the same
 * values, in any order: a dataset does not record the order in which the model writes a list. A value that is in
 * one list two times must be in the other list two times. Two arrays with keys compare with their keys, and each
 * other value compares as ExactMatch does.
 */
final class Equals extends Scorer
{
    protected function compare(mixed $expected, mixed $output): bool
    {
        if (is_array($expected) && is_array($output) && array_is_list($expected) && array_is_list($output)) {
            sort($expected);
            sort($output);
        }

        return $expected === $output;
    }
}
