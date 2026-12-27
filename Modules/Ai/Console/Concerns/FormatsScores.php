<?php

namespace Modules\Ai\Console\Concerns;

use Illuminate\Support\Collection;
use Modules\Ai\Evals\FieldScore;
use Modules\Ai\Evals\Metric;

/**
 * The lines of a score that ai:eval and ai:eval:show print in the same form, so a run on the terminal and a
 * stored run read the same. RunReport uses them for ai:eval, from a summary. ai:eval:show uses them from a
 * stored run.
 */
trait FormatsScores
{
    /**
     * "Cases: 38. Answered: 38. Passed: 36 (94.7%). Not valid: 0. Provider errors: 0."
     */
    private function countsLine(int $cases, int $answered, int $passed, int $notValid, int $errors): string
    {
        return sprintf(
            'Cases: %d. Answered: %d. Passed: %d (%s). Not valid: %d. Provider errors: %d.',
            $cases,
            $answered,
            $passed,
            $this->percent($passed, $answered),
            $notValid,
            $errors,
        );
    }

    /**
     * "category: 38/38 (100.0%). priority: 36/38 (94.7%). ..."
     *
     * @param  iterable<FieldScore>  $scores
     */
    private function fieldScoresLine(iterable $scores): string
    {
        $parts = [];

        foreach ($scores as $score) {
            $parts[] = sprintf('%s: %d/%d (%s)', $score->field, $score->correct, $score->scored, $this->percent($score->correct, $score->scored));
        }

        return implode('. ', $parts).'.';
    }

    /**
     * "  answered: 66 cases. Passed: 60/66 (90.9%). hit_at_1: 60/66 (90.9%). hit_at_k: 65/66 (98.5%)." A field that no
     * case of the group scores is not in the line. The metrics of the group come after its fields (HasMetrics).
     *
     * @param  iterable<FieldScore>  $scores
     * @param  list<Metric>  $metrics
     */
    private function groupLine(string $group, int $cases, int $answered, int $passed, iterable $scores, array $metrics = []): string
    {
        $scores = Collection::make($scores)->filter(fn (FieldScore $score): bool => $score->scored > 0);

        return sprintf(
            '  %s: %d %s. Passed: %d/%d (%s).%s%s',
            $group,
            $cases,
            $cases === 1 ? 'case' : 'cases',
            $passed,
            $answered,
            $this->percent($passed, $answered),
            $scores->isEmpty() ? '' : ' '.$this->fieldScoresLine($scores),
            rtrim(' '.$this->metricsLine($metrics)),
        );
    }

    /**
     * "recall_at_5: 58/61 (95.1%). recall_at_10: 60/61 (98.4%). mrr: 0.833." A metric that covers no case is not in the
     * line, so the line is empty for an eval with no metrics, and for a run that was stored before they existed.
     *
     * @param  list<Metric>  $metrics
     */
    private function metricsLine(array $metrics): string
    {
        return implode(' ', array_map(
            fn (Metric $metric): string => "{$metric->name}: {$metric->text()}.",
            array_filter($metrics, fn (Metric $metric): bool => $metric->cases > 0),
        ));
    }

    /**
     * "Input tokens: 87,998 (cache rate 81.2%: 71,456 read, 9,120 written). Output tokens: 5,121. Duration: 61.9 s.
     * Cost: $0.2272." A run stored before the price table existed has no cost, and a run stored before the cache
     * columns existed has no cache counts: the line says so, or leaves the part out.
     */
    private function tokensLine(int $inputTokens, int $outputTokens, int $durationMs, ?float $costUsd, ?int $cacheReadTokens = null, ?int $cacheWriteTokens = null): string
    {
        return sprintf(
            'Input tokens: %s%s. Output tokens: %s. Duration: %s s. Cost: %s.',
            number_format($inputTokens),
            $cacheReadTokens === null ? '' : sprintf(
                ' (cache rate %s: %s read, %s written)',
                $this->percent($cacheReadTokens, $inputTokens),
                number_format($cacheReadTokens),
                number_format($cacheWriteTokens ?? 0),
            ),
            number_format($outputTokens),
            number_format($durationMs / 1000, 1),
            $costUsd === null ? 'unknown' : $this->usd($costUsd),
        );
    }

    /**
     * "Time to the first text: median 3.9 s, longest 14.1 s. Time of a case: median 6.2 s, longest 14.2 s." Only for
     * a run of an eval that reads a stream: null when no case has a time to the first text. A case without text
     * (an error of the AI provider, an answer that the app refused) is not in the first part.
     *
     * @param  list<?int>  $firstTextMs  one for each case
     * @param  list<int>  $durationMs  one for each case
     */
    private function timesLine(array $firstTextMs, array $durationMs): ?string
    {
        $firstText = array_values(array_filter($firstTextMs, fn (?int $ms): bool => $ms !== null));

        if ($firstText === [] || $durationMs === []) {
            return null;
        }

        return sprintf(
            'Time to the first text: median %s s, longest %s s. Time of a case: median %s s, longest %s s.',
            number_format($this->median($firstText) / 1000, 1),
            number_format(max($firstText) / 1000, 1),
            number_format($this->median($durationMs) / 1000, 1),
            number_format(max($durationMs) / 1000, 1),
        );
    }

    /**
     * The middle value; for an even count, the mean of the two middle values.
     *
     * @param  non-empty-list<int>  $values
     */
    private function median(array $values): float
    {
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * "$0.2272": four decimals, because one case costs a fraction of a cent. A cost above zero and below $0.00005, such as
     * the cost of an embedding request, is "<$0.0001": four zeros would say that it is free.
     */
    private function usd(float $usd): string
    {
        return $usd > 0 && $usd < 0.00005 ? '<$0.0001' : '$'.number_format($usd, 4);
    }

    private function percent(int $part, int $whole): string
    {
        return $whole === 0 ? '-' : number_format($part / $whole * 100, 1).'%';
    }
}
