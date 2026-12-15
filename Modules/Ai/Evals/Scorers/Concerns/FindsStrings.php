<?php

namespace Modules\Ai\Evals\Scorers\Concerns;

/**
 * For a scorer that looks for strings in a text.
 */
trait FindsStrings
{
    /**
     * The strings of the list that the text contains, in the order of the list. No string when the value is not
     * a list or the text is not a string.
     *
     * @return list<string>
     */
    private function found(mixed $strings, mixed $text): array
    {
        if (! is_array($strings) || ! is_string($text)) {
            return [];
        }

        return array_values(array_filter($strings, fn (mixed $string): bool => is_string($string) && str_contains($text, $string)));
    }
}
