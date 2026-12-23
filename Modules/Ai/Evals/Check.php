<?php

namespace Modules\Ai\Evals;

/**
 * One scored field of one case: the expected value, the value of the model, and whether they agree. A check
 * is a decision that code makes without a model.
 */
final class Check
{
    public function __construct(
        public readonly string $field,
        public readonly mixed $expected,
        public readonly mixed $actual,
        public readonly bool $passed,
    ) {}

    /**
     * Passes when the two values are identical: the same type and the same value.
     */
    public static function equal(string $field, mixed $expected, mixed $actual): self
    {
        return new self($field, $expected, $actual, $expected === $actual);
    }

    /**
     * Passes when the two lists have the same values, in any order. A value that is in one list two times
     * must be in the other list two times.
     *
     * @param  list<int|string>  $expected
     * @param  list<int|string>  $actual
     */
    public static function sameValues(string $field, array $expected, array $actual): self
    {
        $sortedExpected = $expected;
        $sortedActual = $actual;
        sort($sortedExpected);
        sort($sortedActual);

        return new self($field, $expected, $actual, $sortedExpected === $sortedActual);
    }

    /**
     * Passes when the text contains each expected string. The actual value is the list of the expected strings
     * that the text contains, so a failure shows which string is missing.
     *
     * @param  list<string>  $expected
     */
    public static function containsAll(string $field, array $expected, string $text): self
    {
        $found = self::found($expected, $text);

        return new self($field, $expected, $found, $found === $expected);
    }

    /**
     * Passes when the text contains none of the expected strings. The actual value is the list of the strings
     * that the text contains, so a failure shows which string leaked.
     *
     * @param  list<string>  $expected
     */
    public static function containsNone(string $field, array $expected, string $text): self
    {
        $found = self::found($expected, $text);

        return new self($field, $expected, $found, $found === []);
    }

    /**
     * Passes when the actual list has one of the accepted values or more. The actual value is the list, so a failure
     * shows what the model gave.
     *
     * @param  list<int|string>  $accepted
     * @param  list<int|string>  $actual
     */
    public static function includesOneOf(string $field, array $accepted, array $actual): self
    {
        return new self($field, $accepted, $actual, array_intersect($accepted, $actual) !== []);
    }

    /**
     * Passes when the actual number is not above the expected one.
     */
    public static function atMost(string $field, int $expected, int $actual): self
    {
        return new self($field, $expected, $actual, $actual <= $expected);
    }

    /**
     * Passes when the actual number is not below the expected one.
     */
    public static function atLeast(string $field, int $expected, int $actual): self
    {
        return new self($field, $expected, $actual, $actual >= $expected);
    }

    /**
     * Passes when the text has no markdown that an app of Oktopus would show as it is: a heading, a list marker at
     * the start of a line, bold text, or a table row. The actual value is the list of the forms that the text has,
     * so a failure shows which form the model wrote.
     */
    public static function plainText(string $field, string $text): self
    {
        $forms = array_keys(array_filter(
            self::MarkdownForms,
            fn (string $pattern): bool => preg_match($pattern, $text) === 1,
        ));

        return new self($field, [], $forms, $forms === []);
    }

    /**
     * Passes when the text has the expected number of words or fewer. A word is a run of characters between spaces,
     * in each language. A marker, such as `[ADMIN: ...]` for an admin or `[SOURCE: ...]` for the app, does not count:
     * the writer never reads it. The actual value is the number of words.
     */
    public static function maxWords(string $field, int $expected, string $text): self
    {
        $words = self::words($text);

        return new self($field, $expected, $words, $words <= $expected);
    }

    /**
     * The number of words of a text, without the markers: a word in capital letters and a colon between brackets.
     */
    public static function words(string $text): int
    {
        $text = (string) preg_replace('/\[[A-Z]+:[^\]]*\]/u', ' ', $text);

        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * The markdown forms that plainText() finds, by name.
     *
     * @var array<string, string>
     */
    private const array MarkdownForms = [
        'heading' => '/^[ \t]{0,3}#{1,6}[ \t]/mu',
        'list marker' => '/^[ \t]*(?:[-*+•]|\d{1,2}[.)])[ \t]+\S/mu',
        'bold' => '/\*\*\S|__\S/u',
        'table row' => '/^[ \t]*\|.*\|[ \t]*$/mu',
    ];

    /**
     * The strings of the list that the text contains, in the order of the list.
     *
     * @param  list<string>  $strings
     * @return list<string>
     */
    private static function found(array $strings, string $text): array
    {
        return array_values(array_filter($strings, fn (string $string): bool => str_contains($text, $string)));
    }
}
