<?php

namespace Modules\Ai\Console\Concerns;

use Modules\Ai\Evals\FieldScore;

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
     * "Input tokens: 87,998. Output tokens: 5,121. Duration: 61.9 s."
     */
    private function tokensLine(int $inputTokens, int $outputTokens, int $durationMs): string
    {
        return sprintf(
            'Input tokens: %s. Output tokens: %s. Duration: %s s.',
            number_format($inputTokens),
            number_format($outputTokens),
            number_format($durationMs / 1000, 1),
        );
    }

    private function percent(int $part, int $whole): string
    {
        return $whole === 0 ? '-' : number_format($part / $whole * 100, 1).'%';
    }
}
