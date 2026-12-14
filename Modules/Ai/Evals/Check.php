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
}
