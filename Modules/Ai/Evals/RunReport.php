<?php

namespace Modules\Ai\Evals;

use Modules\Ai\Enums\CaseStatus;

/**
 * The text of one run for the terminal: the lines that ai:eval writes. The report makes each line, and the
 * command writes it.
 */
final class RunReport
{
    /** The width of the id column. */
    private const int IdWidth = 30;

    /** @var list<string> the names of the scorers, in the sequence of the columns */
    private readonly array $fields;

    /**
     * @param  list<Scorer>  $scorers  the scorers of the eval, in the sequence of the columns
     */
    public function __construct(array $scorers)
    {
        $this->fields = array_map(fn (Scorer $scorer): string => $scorer->name(), $scorers);
    }

    public function header(): string
    {
        $columns = array_map(fn (string $field): string => $this->pad($field, $field), $this->fields);

        return sprintf('%-'.self::IdWidth.'s  %s  %6s  %6s', 'Case', implode('  ', $columns), 'Input', 'Output');
    }

    /**
     * One line for one case: the id, one mark for each field, and the tokens. `ok` is a correct value, `FAIL`
     * a wrong one, and `-` a field that the case does not score. An answer that the app refused and an error
     * of the AI provider take the place of the marks.
     */
    public function caseLine(CaseResult $result): string
    {
        $id = sprintf('%-'.self::IdWidth.'s', $result->case->id);
        $output = $result->output;

        return match ($output->status) {
            CaseStatus::Error => sprintf('%s  ERROR: %s', $id, $output->error),
            CaseStatus::NotValid => sprintf('%s  NOT VALID: %-'.($this->marksWidth() - 11).'s  %6d  %6d', $id, $output->failureReason, $output->inputTokens, $output->outputTokens),
            CaseStatus::Accepted => sprintf('%s  %s  %6d  %6d', $id, $this->marks($result), $output->inputTokens, $output->outputTokens),
        };
    }

    /**
     * One line for each score that failed and each answer that the app refused: what the eval expected and
     * what the model wrote. The lines have a heading and an empty line after them. A run without a failure
     * has no line.
     *
     * @return list<string>
     */
    public function failures(RunSummary $summary): array
    {
        $lines = [];

        foreach ($summary->results as $result) {
            if ($result->status() === CaseStatus::NotValid) {
                $lines[] = sprintf('  %s  the answer is not valid: %s', $result->case->id, $result->output->failureReason);
            }

            foreach ($result->failedScores() as $score) {
                $lines[] = sprintf('  %s  %s: expected %s, got %s', $result->case->id, $score->name, json_encode($score->expected), json_encode($score->output));
            }
        }

        return $lines === [] ? [] : ['Failed checks:', ...$lines, ''];
    }

    /**
     * "Cases: 38. Answered: 38. Passed: 36 (94.7%). Not valid: 0. Provider errors: 0."
     */
    public function totals(RunSummary $summary): string
    {
        return sprintf(
            'Cases: %d. Answered: %d. Passed: %d (%s). Not valid: %d. Provider errors: %d.',
            $summary->cases(),
            $summary->answered(),
            $summary->passed(),
            $this->percent($summary->score()),
            $summary->notValid(),
            $summary->errors(),
        );
    }

    /**
     * "category: 38/38 (100.0%). priority: 33/38 (86.8%). ..."
     */
    public function fieldScores(RunSummary $summary): string
    {
        return $summary->fieldScores()
            ->map(fn (FieldScore $score): string => sprintf('%s: %d/%d (%s)', $score->field, $score->correct, $score->scored, $this->percent($score->share())))
            ->implode('. ').'.';
    }

    public function usage(RunSummary $summary, float $seconds): string
    {
        return sprintf(
            'Input tokens: %s. Output tokens: %s. Duration: %s s.',
            number_format($summary->inputTokens()),
            number_format($summary->outputTokens()),
            number_format($seconds, 1),
        );
    }

    private function marks(CaseResult $result): string
    {
        return implode('  ', array_map(function (string $field) use ($result): string {
            $score = $result->score($field);

            return $this->pad($field, $score === null ? '-' : ($score->passed ? 'ok' : 'FAIL'));
        }, $this->fields));
    }

    private function percent(?float $share): string
    {
        return $share === null ? '-' : number_format($share * 100, 1).'%';
    }

    /**
     * The text in the width of the column of the field.
     */
    private function pad(string $field, string $text): string
    {
        return sprintf('%-'.$this->width($field).'s', $text);
    }

    private function width(string $field): int
    {
        return max(strlen($field), 4);
    }

    private function marksWidth(): int
    {
        return array_sum(array_map($this->width(...), $this->fields)) + 2 * (count($this->fields) - 1);
    }
}
