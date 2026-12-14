<?php

namespace Modules\Ai\Evals;

use Illuminate\Support\Collection;
use Modules\Ai\Enums\CaseStatus;

/**
 * What one case gave in one run: the case, the output of the task, one score for each scorer that scored the
 * output, and the time and the cost of the request. The runner makes it (EvalRunner). The status of the result is the status of its output (CaseStatus),
 * and only an accepted output has scores.
 */
final class CaseResult
{
    /** @var Collection<int, Score> one for each scored field of the case; empty when there is no answer to score */
    public readonly Collection $scores;

    /**
     * @param  iterable<Score>  $scores
     * @param  int  $durationMs  the time of the request to the AI provider: the runner measures it
     * @param  float  $costUsd  the cost of the request in USD, from the tokens and the prices of the model: the runner calculates it
     */
    public function __construct(
        public readonly EvalCase $case,
        public readonly Output $output,
        iterable $scores = [],
        public readonly int $durationMs = 0,
        public readonly float $costUsd = 0.0,
    ) {
        $this->scores = Collection::make($scores)->values();
    }

    public function status(): CaseStatus
    {
        return $this->output->status;
    }

    /**
     * True when the model answered: the case counts in the score, as a pass or a failure.
     */
    public function hasAnswer(): bool
    {
        return $this->output->status !== CaseStatus::Error;
    }

    /**
     * True when the model answered, the app accepted the answer, and each scored field is correct.
     */
    public function passed(): bool
    {
        return $this->output->status === CaseStatus::Accepted && $this->failedScores()->isEmpty();
    }

    /**
     * @return Collection<int, Score>
     */
    public function failedScores(): Collection
    {
        return $this->scores->reject(fn (Score $score): bool => $score->passed)->values();
    }

    /**
     * The score of one scorer. Null when the case does not score the field, or when there is no answer to score.
     */
    public function score(string $name): ?Score
    {
        return $this->scores->first(fn (Score $score): bool => $score->name === $name);
    }
}
