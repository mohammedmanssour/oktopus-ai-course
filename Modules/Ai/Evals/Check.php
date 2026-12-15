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
     * Passes when the actual number is not above the expected one.
     */
    public static function atMost(string $field, int $expected, int $actual): self
    {
        return new self($field, $expected, $actual, $actual <= $expected);
    }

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
