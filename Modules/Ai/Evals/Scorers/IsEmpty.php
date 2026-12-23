<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the list of the output is empty: the output has nothing that must not be there. The expected value
 * of a case is a flag: the case scores the field or does not. The score expects an empty list, and it keeps the
 * list of the output, so a failure shows what the list has.
 */
final class IsEmpty extends Scorer
{
    protected function compare(mixed $expected, mixed $output): bool
    {
        return $output === [];
    }

    /**
     * @return list<never>
     */
    protected function recordedExpected(mixed $expected): array
    {
        return [];
    }
}
