<?php

namespace Modules\Ai\Evals;

use Illuminate\Support\Collection;
use Modules\Ai\Enums\CaseStatus;

/**
 * The scores of one run, from the results of its cases.
 *
 * The score of the run is the share of the cases with an answer that passed: each scored field correct, and
 * no answer refused. It is the one number that compares two runs. The score of a field is the share of the
 * answers with that field correct, among the answers that the app accepted and that score the field. It
 * says what changed between two runs.
 */
final class RunSummary
{
    /** @var Collection<int, CaseResult> */
    public readonly Collection $results;

    /**
     * @param  list<Scorer>  $scorers  the scorers of the eval, in the sequence of the columns
     * @param  iterable<CaseResult>  $results
     */
    public function __construct(
        private readonly array $scorers,
        iterable $results,
    ) {
        $this->results = Collection::make($results)->values();
    }

    /**
     * The summary of some cases of the run only, such as the cases of one group, with the same scorers.
     *
     * @param  list<string>  $caseIds
     */
    public function only(array $caseIds): self
    {
        return new self($this->scorers, $this->results->filter(fn (CaseResult $result): bool => in_array($result->case->id, $caseIds, true)));
    }

    public function cases(): int
    {
        return $this->results->count();
    }

    /**
     * The number of cases with an answer, accepted or not valid. These cases count in the score.
     */
    public function answered(): int
    {
        return $this->results->filter(fn (CaseResult $result): bool => $result->hasAnswer())->count();
    }

    public function passed(): int
    {
        return $this->results->filter(fn (CaseResult $result): bool => $result->passed())->count();
    }

    public function notValid(): int
    {
        return $this->results->filter(fn (CaseResult $result): bool => $result->status() === CaseStatus::NotValid)->count();
    }

    public function errors(): int
    {
        return $this->results->filter(fn (CaseResult $result): bool => $result->status() === CaseStatus::Error)->count();
    }

    /**
     * The share of the cases with an answer that passed, from 0 to 1. Null when no case has an answer.
     */
    public function score(): ?float
    {
        return $this->answered() === 0 ? null : $this->passed() / $this->answered();
    }

    /**
     * One score for each scorer of the eval, in the sequence of the scorers.
     *
     * @return Collection<int, FieldScore>
     */
    public function fieldScores(): Collection
    {
        return Collection::make($this->scorers)->map(function (Scorer $scorer): FieldScore {
            $scores = $this->results
                ->map(fn (CaseResult $result): ?Score => $result->score($scorer->name()))
                ->filter();

            return new FieldScore($scorer->name(), $scores->filter(fn (Score $score): bool => $score->passed)->count(), $scores->count());
        });
    }

    public function inputTokens(): int
    {
        return (int) $this->results->sum(fn (CaseResult $result): int => $result->output->inputTokens);
    }

    /**
     * The input tokens that the AI provider read from the prompt cache, in each case: a part of inputTokens().
     */
    public function cacheReadTokens(): int
    {
        return (int) $this->results->sum(fn (CaseResult $result): int => $result->output->cacheReadTokens ?? 0);
    }

    /**
     * The input tokens that the AI provider wrote to the prompt cache, in each case: a part of inputTokens().
     */
    public function cacheWriteTokens(): int
    {
        return (int) $this->results->sum(fn (CaseResult $result): int => $result->output->cacheWriteTokens ?? 0);
    }

    public function outputTokens(): int
    {
        return (int) $this->results->sum(fn (CaseResult $result): int => $result->output->outputTokens);
    }

    /**
     * The cost of the run in USD: the sum of the cost of each case.
     */
    public function costUsd(): float
    {
        return (float) $this->results->sum(fn (CaseResult $result): float => $result->costUsd);
    }
}
