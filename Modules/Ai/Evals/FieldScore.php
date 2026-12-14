<?php

namespace Modules\Ai\Evals;

/**
 * The score of one field in one run: the number of answers with the field correct, and the number of answers
 * that score it.
 */
final class FieldScore
{
    public function __construct(
        public readonly string $field,
        public readonly int $correct,
        public readonly int $scored,
    ) {}

    /**
     * The share of the answers with the field correct, from 0 to 1. Null when no answer scores the field.
     */
    public function share(): ?float
    {
        return $this->scored === 0 ? null : $this->correct / $this->scored;
    }
}
