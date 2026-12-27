<?php

namespace Modules\Ai\Evals;

/**
 * One number of an eval that is not a passed field, such as the recall of a search (HasMetrics). The metrics of a search
 * come from the ranks of the correct result: 1 for the first result of a case, and null when the search did not return it.
 * A case with a null rank counts, because it is a miss. An eval leaves out a case that has no correct result to find.
 *
 * With no case, the value is null and not 0: nothing was measured.
 */
final class Metric
{
    /**
     * @param  ?float  $value  from 0 to 1; null with no case
     * @param  int  $cases  the cases that the value covers
     * @param  ?int  $correct  the cases that count as correct, for a share; null for a mean
     */
    private function __construct(
        public readonly string $name,
        public readonly ?float $value,
        public readonly int $cases,
        public readonly ?int $correct = null,
    ) {}

    /**
     * Recall at k: the share of the cases whose correct result is in the first k results. It says if a stage that
     * collects candidates found the result. It does not say at which position.
     *
     * @param  list<?int>  $ranks
     */
    public static function recallAt(int $k, array $ranks): self
    {
        $cases = count($ranks);
        $correct = count(array_filter($ranks, fn (?int $rank): bool => $rank !== null && $rank <= $k));

        return new self("recall_at_{$k}", $cases === 0 ? null : $correct / $cases, $cases, $correct);
    }

    /**
     * The mean reciprocal rank: the mean of 1 divided by the rank, with 0 for a case with no rank. It says how near to
     * the first position a stage that orders the results puts the correct one.
     *
     * @param  list<?int>  $ranks
     */
    public static function meanReciprocalRank(array $ranks): self
    {
        $cases = count($ranks);
        $sum = array_sum(array_map(fn (?int $rank): float => $rank === null ? 0.0 : 1 / $rank, $ranks));

        return new self('mrr', $cases === 0 ? null : $sum / $cases, $cases);
    }

    /**
     * "58/61 (95.1%)" for a share, "0.833" for a mean, and "-" with no case.
     */
    public function text(): string
    {
        return match (true) {
            $this->value === null => '-',
            $this->correct === null => number_format($this->value, 3),
            default => sprintf('%d/%d (%s%%)', $this->correct, $this->cases, number_format($this->value * 100, 1)),
        };
    }
}
