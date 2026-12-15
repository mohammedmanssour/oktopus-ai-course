<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;
use Modules\Ai\Evals\Scorers\Concerns\FindsStrings;

/**
 * Correct when the text of the output contains each expected string. The score keeps the list of the expected
 * strings that the text contains, so a failure shows which string is missing.
 */
final class ContainsAll extends Scorer
{
    use FindsStrings;

    protected function compare(mixed $expected, mixed $output): bool
    {
        return is_array($expected) && $this->found($expected, $output) === array_values($expected);
    }

    /**
     * @return list<string>
     */
    protected function recorded(mixed $expected, mixed $output): array
    {
        return $this->found($expected, $output);
    }
}
