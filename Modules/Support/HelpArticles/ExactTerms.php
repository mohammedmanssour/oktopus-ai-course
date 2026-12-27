<?php

namespace Modules\Support\HelpArticles;

use Illuminate\Support\Str;

/**
 * Finds the exact terms of a text: a text that a user copies and that must match letter for letter (ADR 0051). Code
 * sees two signs, and no model decides:
 *
 * - A word with an underscore, such as `insufficient_funds`. A part of an email address is not one.
 * - A text between quotation marks: "…", “…”, or «…». An open quotation mark with no end gives nothing. A single
 *   quotation mark is not a sign, because it is also an apostrophe.
 *
 * A term has a letter: an amount or an id of a user is in no help article. A term above the maximum length is left out
 * whole, because a cut text is not the text that the user copied. Each term costs one phrase in the query, so the count
 * has a maximum too.
 *
 * The signs have limits. A code with spaces and a message with no quotation marks are not found, and a code with a wrong
 * letter is found but matches no chunk. The vector search stays for them.
 */
final class ExactTerms
{
    public const int MaxTerms = 3;

    public const int MaxCharacters = 120;

    private const string Quoted = '/"([^"]*)"|“([^”]*)”|«([^»]*)»/u';

    private const string WithUnderscore = '/(?<![\w@.\-])[\p{L}\p{N}]+(?:_[\p{L}\p{N}]+)+(?![\w@\-])/u';

    /**
     * @return list<string> the terms in lower case, each one time: the quoted texts first, then the codes
     */
    public static function in(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');

        preg_match_all(self::Quoted, $text, $quoted, PREG_SET_ORDER);
        preg_match_all(self::WithUnderscore, $text, $codes);

        $terms = array_map(
            fn (string $term): string => Str::of($term)->squish()->lower()->value(),
            [...array_map(fn (array $match): string => (string) end($match), $quoted), ...$codes[0]],
        );

        $terms = array_filter($terms, fn (string $term): bool => preg_match('/\p{L}/u', $term) === 1 && mb_strlen($term) <= self::MaxCharacters);

        return array_slice(array_values(array_unique($terms)), 0, self::MaxTerms);
    }
}
