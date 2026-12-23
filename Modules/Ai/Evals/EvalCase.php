<?php

namespace Modules\Ai\Evals;

/**
 * One case of an eval dataset: what the model gets, and the correct value of each scored field. The task of an
 * eval reads the input, and the scorers of the eval read the expected values.
 */
final class EvalCase
{
    /**
     * @param  string  $source  where the case comes from: `demo` for a support request of the demo data, `edge` for a case that a human wrote for one failure
     * @param  array<string, mixed>  $input  what the eval gives the model. The eval knows its keys.
     * @param  array<string, mixed>  $expected  the correct value of each scored field. A field that is absent is not scored: two admins would disagree on it.
     * @param  ?string  $note  why the labels are what they are, for the person who reviews the dataset
     * @param  ?string  $group  the kind of case, for a dataset with groups: `answered`. ai:eval runs one group with --group, and gives the score of each group
     */
    public function __construct(
        public readonly string $id,
        public readonly string $source,
        public readonly array $input,
        public readonly array $expected,
        public readonly ?string $note = null,
        public readonly ?string $group = null,
    ) {}

    /**
     * True when the case has an expected value for the field.
     */
    public function hasExpectedValueFor(string $field): bool
    {
        return array_key_exists($field, $this->expected);
    }
}
