<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the text of the output has the expected number of words or fewer. A word is a run of characters
 * between spaces, in each language. A marker, such as `[ADMIN: ...]` for an admin or `[SOURCE: ...]` for the app,
 * does not count: the writer never reads it. The score keeps the number of words.
 */
final class MaxWords extends Scorer
{
    /**
     * The number of words of a text, without the markers: a word in capital letters and a colon between brackets.
     */
    public static function words(string $text): int
    {
        $text = (string) preg_replace('/\[[A-Z]+:[^\]]*\]/u', ' ', $text);

        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    protected function compare(mixed $expected, mixed $output): bool
    {
        return is_int($expected) && is_string($output) && self::words($output) <= $expected;
    }

    protected function recorded(mixed $expected, mixed $output): ?int
    {
        return is_string($output) ? self::words($output) : null;
    }
}
