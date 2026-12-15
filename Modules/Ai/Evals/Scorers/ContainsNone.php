<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;
use Modules\Ai\Evals\Scorers\Concerns\FindsStrings;

/**
 * Correct when the text of the output contains none of the expected strings. The score keeps the list of the
 * strings that the text contains, so a failure shows which string leaked.
 */
final class ContainsNone extends Scorer
{
    use FindsStrings;

    protected function compare(mixed $expected, mixed $output): bool
    {
        return is_string($output) && $this->found($expected, $output) === [];
    }

    /**
     * @return list<string>
     */
    protected function recorded(mixed $expected, mixed $output): array
    {
        return $this->found($expected, $output);
    }
}
