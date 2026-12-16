<?php

namespace Modules\Ai\Console\Concerns;

/**
 * The lines of a score that ai:eval and ai:eval:show print in the same form, so a run on the terminal and a
 * stored run read the same.
 */
trait FormatsScores
{
    /**
     * "Cases: 38. Scored: 38. Passed: 36 (94.7%). Not valid: 0. Provider errors: 0."
     */
    private function countsLine(int $cases, int $scored, int $passed, int $notValid, int $errors): string
    {
        return sprintf(
            'Cases: %d. Scored: %d. Passed: %d (%s). Not valid: %d. Provider errors: %d.',
            $cases,
            $scored,
            $passed,
            $this->percent($passed, $scored),
            $notValid,
            $errors,
        );
    }

    /**
     * "category: 38/38 (100.0%). priority: 36/38 (94.7%). ..."
     *
     * @param  array<string, array{correct: int, scored: int}>  $scores
     */
    private function fieldScoresLine(array $scores): string
    {
        $parts = [];

        foreach ($scores as $field => $score) {
            $parts[] = sprintf('%s: %d/%d (%s)', $field, $score['correct'], $score['scored'], $this->percent($score['correct'], $score['scored']));
        }

        return implode('. ', $parts).'.';
    }

    /**
     * "Input tokens: 87,998. Output tokens: 5,121. Duration: 61.9 s. Cost: $0.2272." A run stored before the
     * price table existed has no cost, and the line says so.
     */
    private function tokensLine(int $inputTokens, int $outputTokens, int $durationMs, ?float $costUsd): string
    {
        return sprintf(
            'Input tokens: %s. Output tokens: %s. Duration: %s s. Cost: %s.',
            number_format($inputTokens),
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
     * "$0.2272": four decimals, because one case costs a fraction of a cent.
     */
    private function usd(float $usd): string
    {
        return '$'.number_format($usd, 4);
    }

    private function percent(int $part, int $whole): string
    {
        return $whole === 0 ? '-' : number_format($part / $whole * 100, 1).'%';
    }
}
