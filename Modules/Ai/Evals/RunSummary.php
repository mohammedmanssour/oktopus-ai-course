<?php

namespace Modules\Ai\Evals;

/**
 * The scores of one run, from the results of its cases.
 *
 * The score of the run is the share of the scored cases that passed: each scored field correct, and no
 * answer refused. It is the one number that compares two runs. The score of a field is the share of the
 * answers with that field correct, among the answers that the app accepted and that score the field. It
 * says what changed between two runs.
 */
final class RunSummary
{
    /**
     * @param  list<string>  $fields
     * @param  list<CaseResult>  $results
     */
    public function __construct(
        private readonly array $fields,
        public readonly array $results,
    ) {}

    /**
     * The summary of some cases of the run only, such as the cases of one group, with the same fields.
     *
     * @param  list<string>  $caseIds
     */
    public function only(array $caseIds): self
    {
        return new self($this->fields, array_values(array_filter($this->results, fn (CaseResult $result): bool => in_array($result->caseId, $caseIds, true))));
    }

    public function cases(): int
    {
        return count($this->results);
    }

    public function scored(): int
    {
        return count(array_filter($this->results, fn (CaseResult $result): bool => $result->isScored()));
    }

    public function passed(): int
    {
        return count(array_filter($this->results, fn (CaseResult $result): bool => $result->passed()));
    }

    public function notValid(): int
    {
        return count(array_filter($this->results, fn (CaseResult $result): bool => $result->failureReason !== null));
    }

    public function errors(): int
    {
        return $this->cases() - $this->scored();
    }

    /**
     * The share of the scored cases that passed, from 0 to 1. Null when no case was scored.
     */
    public function score(): ?float
    {
        return $this->scored() === 0 ? null : $this->passed() / $this->scored();
    }

    /**
     * For each field: the number of answers with the field correct, and the number of answers that score it.
     *
     * @return array<string, array{correct: int, scored: int}>
     */
    public function fieldScores(): array
    {
        $scores = [];

        foreach ($this->fields as $field) {
            $checks = array_filter(array_map(fn (CaseResult $result): ?Check => $result->check($field), $this->results));

            $scores[$field] = [
                'correct' => count(array_filter($checks, fn (Check $check): bool => $check->passed)),
                'scored' => count($checks),
            ];
        }

        return $scores;
    }

    public function inputTokens(): int
    {
        return array_sum(array_map(fn (CaseResult $result): int => $result->inputTokens, $this->results));
    }

    /**
     * The input tokens that the AI provider read from the prompt cache, in each case: a part of inputTokens().
     */
    public function cacheReadTokens(): int
    {
        return array_sum(array_map(fn (CaseResult $result): int => $result->cacheReadTokens ?? 0, $this->results));
    }

    /**
     * The input tokens that the AI provider wrote to the prompt cache, in each case: a part of inputTokens().
     */
    public function cacheWriteTokens(): int
    {
        return array_sum(array_map(fn (CaseResult $result): int => $result->cacheWriteTokens ?? 0, $this->results));
    }

    public function outputTokens(): int
    {
        return array_sum(array_map(fn (CaseResult $result): int => $result->outputTokens, $this->results));
    }

    /**
     * The cost of the run in USD: the sum of the cost of each case.
     */
    public function costUsd(): float
    {
        return array_sum(array_map(fn (CaseResult $result): float => $result->costUsd, $this->results));
    }
}
