<?php

namespace Modules\Ai\Evals;

use Illuminate\Support\Collection;
use Modules\Ai\Console\Concerns\FormatsScores;
use Modules\Ai\Enums\CaseStatus;
use Modules\Ai\Enums\ModelKind;

/**
 * The text of one run for the terminal: the lines that ai:eval writes. The report makes each line, and the
 * command writes it. The lines of the scores come from FormatsScores, so ai:eval:show prints a stored run in
 * the same form.
 */
final class RunReport
{
    use FormatsScores;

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

        return sprintf('%-'.self::IdWidth.'s  %s  %6s  %6s  %8s', 'Case', implode('  ', $columns), 'Input', 'Output', 'Cost');
    }

    /**
     * One line for one case: the id, one mark for each field, the tokens, and the cost. `ok` is a correct value,
     * `FAIL` a wrong one, and `-` a field that the case does not score. An answer that the app refused and an
     * error of the AI provider take the place of the marks.
     */
    public function caseLine(CaseResult $result): string
    {
        $id = sprintf('%-'.self::IdWidth.'s', $result->case->id);
        $output = $result->output;

        return match ($output->status) {
            CaseStatus::Error => sprintf('%s  ERROR: %s', $id, $output->error),
            CaseStatus::NotValid => sprintf('%s  NOT VALID: %-'.($this->marksWidth() - 11).'s  %6d  %6d  %8s', $id, $output->failureReason, $output->inputTokens, $output->outputTokens, $this->usd($result->costUsd)),
            CaseStatus::Accepted => sprintf('%s  %s  %6d  %6d  %8s', $id, $this->marks($result), $output->inputTokens, $output->outputTokens, $this->usd($result->costUsd)),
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
        return $this->countsLine($summary->cases(), $summary->answered(), $summary->passed(), $summary->notValid(), $summary->errors());
    }

    /**
     * "category: 38/38 (100.0%). priority: 33/38 (86.8%). ..."
     */
    public function fieldScores(RunSummary $summary): string
    {
        return $this->fieldScoresLine($summary->fieldScores());
    }

    /**
     * "recall_at_5: 58/61 (95.1%). recall_at_10: 60/61 (98.4%). mrr: 0.833." Empty for an eval with no metrics.
     */
    public function metrics(AgentEval $eval, RunSummary $summary): string
    {
        return $this->metricsLine($this->metricsOf($eval, $summary));
    }

    /**
     * One line for each group of the cases of the run, with a heading. A run whose cases have no group has no
     * line. The metrics of a group come after its fields.
     *
     * @param  Collection<int, EvalCase>  $cases  the cases of the run
     * @return list<string>
     */
    public function groupScores(AgentEval $eval, RunSummary $summary, Collection $cases): array
    {
        $groups = $cases->filter(fn (EvalCase $case): bool => $case->group !== null)->groupBy('group');

        if ($groups->isEmpty()) {
            return [];
        }

        $lines = ['Scores of each group:'];

        foreach ($groups as $group => $groupCases) {
            $scores = $summary->only(array_values($groupCases->pluck('id')->all()));

            $lines[] = $this->groupLine((string) $group, $scores->cases(), $scores->answered(), $scores->passed(), $scores->fieldScores(), $this->metricsOf($eval, $scores));
        }

        return $lines;
    }

    /**
     * An embedding model has no prompt cache, so its line has no cache counts.
     */
    public function usage(RunSummary $summary, int $durationMs, ModelKind $kind): string
    {
        return $kind === ModelKind::Embedding
            ? $this->tokensLine($summary->inputTokens(), $summary->outputTokens(), $durationMs, $summary->costUsd())
            : $this->tokensLine($summary->inputTokens(), $summary->outputTokens(), $durationMs, $summary->costUsd(), $summary->cacheReadTokens(), $summary->cacheWriteTokens());
    }

    /**
     * The times of a run of an eval that reads a stream. Null for a run with no time to the first text.
     */
    public function times(RunSummary $summary): ?string
    {
        return $this->timesLine(
            array_values($summary->results->map(fn (CaseResult $result): ?int => $result->output->firstTextMs)->all()),
            array_values($summary->results->map(fn (CaseResult $result): int => $result->durationMs)->all()),
        );
    }

    /**
     * The metrics of the cases of a summary. An eval with no metrics has none.
     *
     * @return list<Metric>
     */
    private function metricsOf(AgentEval $eval, RunSummary $summary): array
    {
        return $eval instanceof HasMetrics
            ? $eval->metrics(array_values($summary->results->map(fn (CaseResult $result): ?array => $result->output->value)->all()))
            : [];
    }

    private function marks(CaseResult $result): string
    {
        return implode('  ', array_map(function (string $field) use ($result): string {
            $score = $result->score($field);

            return $this->pad($field, $score === null ? '-' : ($score->passed ? 'ok' : 'FAIL'));
        }, $this->fields));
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
