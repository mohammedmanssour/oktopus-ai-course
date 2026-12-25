<?php

namespace Modules\Ai\Evals;

/**
 * Scores one field of the output of the model against the expected value of a case. Code makes the decision,
 * without a model. An eval has one scorer for each field that it scores (AgentEval::scorers()).
 *
 * A scorer class writes one method, compare(), which decides if a value is correct. The scorers of the Ai module
 * are in the Scorers folder: ExactMatch and Equals compare with the expected value, ContainsAll and ContainsNone
 * look for strings in a text, AtMost and AtLeast compare two numbers, PlainText and MaxWords read the format of a text,
 * and IncludesOneOf and IsEmpty read a list.
 * The name of a scorer is the name of its field, so it is also the name of a column of ai:eval.
 *
 * A scorer reads the key of the output that has the name of its field. in() names a different key: two scorers
 * can then read one key, such as the text of an answer. It reads the expected value of the case in the same way,
 * and expectedIn() names a different key: two scorers can then compare with one label of the dataset. expecting()
 * gives one expected value for each case, for a field that the dataset does not label.
 */
abstract class Scorer
{
    /** The key of the output that the scorer reads. Null for the key with the name of the field. */
    private ?string $key = null;

    /** The key of the expected values that the scorer reads. Null for the key with the name of the field. */
    private ?string $expectedKey = null;

    /** True when the scorer has one expected value for each case, and does not read the expected values of a case. */
    private bool $hasFixedExpected = false;

    /** The expected value for each case, when the scorer has one. */
    private mixed $fixedExpected = null;

    final public function __construct(private readonly string $field) {}

    /**
     * A scorer for one field: `ExactMatch::field('priority')`.
     */
    public static function field(string $field): static
    {
        return new static($field);
    }

    /**
     * Reads a different key of the output than the name of the field: `ContainsAll::field('answer_has')->in('text')`.
     */
    public function in(string $key): static
    {
        $this->key = $key;

        return $this;
    }

    /**
     * Reads a different key of the expected values than the name of the field:
     * `IncludesOneOf::field('hit_at_k')->expectedIn('articles')`.
     */
    public function expectedIn(string $key): static
    {
        $this->expectedKey = $key;

        return $this;
    }

    /**
     * Gives one expected value for each case, for a field that the dataset does not label:
     * `Equals::field('readable')->expecting([])`. The scorer then does not read the expected values of a case.
     */
    public function expecting(mixed $value): static
    {
        $this->hasFixedExpected = true;
        $this->fixedExpected = $value;

        return $this;
    }

    public function name(): string
    {
        return $this->field;
    }

    /**
     * Scores the field of one case. Null when the case does not have the expected value that the scorer reads, or
     * when the output does not have the key that the scorer reads: the case does not score it. A scorer with one
     * expected value for each case needs only the key of the output.
     *
     * @param  array<string, mixed>  $output  the value of each field in the output of the model
     * @param  array<string, mixed>  $expected  the expected value of each scored field of the case
     */
    final public function score(array $output, array $expected): ?Score
    {
        $key = $this->key ?? $this->field;
        $expectedKey = $this->expectedKey ?? $this->field;

        if (! array_key_exists($key, $output) || (! $this->hasFixedExpected && ! array_key_exists($expectedKey, $expected))) {
            return null;
        }

        $expectedValue = $this->hasFixedExpected ? $this->fixedExpected : $expected[$expectedKey];

        return new Score(
            $this->field,
            $this->recordedExpected($expectedValue),
            $this->recorded($expectedValue, $output[$key]),
            $this->compare($expectedValue, $output[$key]),
        );
    }

    /**
     * True when the value of the output is correct for the expected value.
     */
    abstract protected function compare(mixed $expected, mixed $output): bool;

    /**
     * What the score keeps as its output: the value of the output. A scorer changes it when a different value
     * says more about a failure. ContainsAll keeps the strings that it found, and not the whole text.
     */
    protected function recorded(mixed $expected, mixed $output): mixed
    {
        return $output;
    }

    /**
     * What the score keeps as its expected value: the expected value of the case. A scorer changes it when the
     * value of the case is a flag, and not the value that the scorer compares with. PlainText keeps an empty list:
     * it expects no markdown form.
     */
    protected function recordedExpected(mixed $expected): mixed
    {
        return $expected;
    }
}
