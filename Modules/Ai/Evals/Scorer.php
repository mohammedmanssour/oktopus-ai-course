<?php

namespace Modules\Ai\Evals;

/**
 * Scores one field of the output of the model against the expected value of a case. Code makes the decision,
 * without a model. An eval has one scorer for each field that it scores (AgentEval::scorers()).
 *
 * A scorer class writes one method, compare(), which decides if a value is correct: ExactMatch and Equals are
 * the two scorers of the Ai module. The name of a scorer is the name of its field, so it is also the name of a
 * column of ai:eval.
 */
abstract class Scorer
{
    final public function __construct(private readonly string $field) {}

    /**
     * A scorer for one field: `ExactMatch::field('priority')`.
     */
    public static function field(string $field): static
    {
        return new static($field);
    }

    public function name(): string
    {
        return $this->field;
    }

    /**
     * Scores the field of one case. Null when the case has no expected value for the field, or when the output
     * does not have the field: the case does not score it.
     *
     * @param  array<string, mixed>  $output  the value of each field in the output of the model
     * @param  array<string, mixed>  $expected  the expected value of each scored field of the case
     */
    final public function score(array $output, array $expected): ?Score
    {
        if (! array_key_exists($this->field, $expected) || ! array_key_exists($this->field, $output)) {
            return null;
        }

        return new Score(
            $this->field,
            $expected[$this->field],
            $output[$this->field],
            $this->compare($expected[$this->field], $output[$this->field]),
        );
    }

    /**
     * True when the value of the output is correct for the expected value.
     */
    abstract protected function compare(mixed $expected, mixed $output): bool;
}
