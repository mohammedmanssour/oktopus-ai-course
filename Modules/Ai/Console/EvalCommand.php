<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Evals\RunSummary;

/**
 * Runs one eval: one request to the AI provider for each case of its dataset, a check of each scored field,
 * and the scores. Each request costs money, so the command states the number of requests and asks before it
 * starts, in each environment: an eval runs on the machine of a developer, where no `production` check
 * protects the budget.
 *
 * An error of the AI provider does not stop the run: its case is not scored, the run continues, and the
 * command exits with a failure code. A run with errors does not decide a change.
 */
#[Signature('ai:eval
    {eval : The name of the eval, such as triage}
    {--model= : The model that answers. Without it: the model of the feature in its configuration}
    {--limit= : The most cases of this run, from the start of the dataset. Without it: each case}
    {--force : Run without a question}')]
#[Description('Run an eval: ask the model for each case of its dataset, score the answers, and show the score of each field and the tokens.')]
class EvalCommand extends Command
{
    use ConfirmableTrait;

    /** The width of the id column. */
    private const int IdWidth = 30;

    public function __construct(private readonly EvalRegistry $evals)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $name = (string) $this->argument('eval');
        $eval = $this->evals->find($name);

        if ($eval === null) {
            $this->error(sprintf('No eval has the name %s. The evals: %s.', $name, implode(', ', $this->evals->names())));

            return self::FAILURE;
        }

        $limit = $this->option('limit');

        if ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit === 0)) {
            $this->error('The limit must be a number above zero.');

            return self::FAILURE;
        }

        $cases = $eval->dataset()->cases;
        $cases = $limit === null ? $cases : array_slice($cases, 0, (int) $limit);

        if (! $this->confirmToProceed(sprintf('This makes %d requests to the AI provider.', count($cases)), fn (): bool => true)) {
            return self::FAILURE;
        }

        $started = microtime(true);
        $results = [];

        $this->line($this->header($eval));

        foreach ($cases as $case) {
            $results[] = $result = $eval->run($case, $this->option('model'));

            $this->line($this->describe($eval, $case, $result));
        }

        $summary = new RunSummary($eval->fields(), $results);

        $this->newLine();
        $this->failures($summary);
        $this->line(sprintf(
            'Cases: %d. Scored: %d. Passed: %d (%s). Not valid: %d. Provider errors: %d.',
            $summary->cases(),
            $summary->scored(),
            $summary->passed(),
            $this->percent($summary->passed(), $summary->scored()),
            $summary->notValid(),
            $summary->errors(),
        ));
        $this->line($this->fieldScores($summary));
        $this->line(sprintf(
            'Input tokens: %s. Output tokens: %s. Duration: %s s.',
            number_format($summary->inputTokens()),
            number_format($summary->outputTokens()),
            number_format(microtime(true) - $started, 1),
        ));

        return $summary->errors() === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function header(AgentEval $eval): string
    {
        $columns = array_map(fn (string $field): string => sprintf('%-'.$this->width($field).'s', $field), $eval->fields());

        return sprintf('%-'.self::IdWidth.'s  %s  %6s  %6s', 'Case', implode('  ', $columns), 'Input', 'Output');
    }

    /**
     * One line for one case: the id, one mark for each field, and the tokens. `ok` is a correct value, `FAIL`
     * a wrong one, and `-` a field that the case does not score. An answer that the app refused and an error
     * of the AI provider take the place of the marks.
     */
    private function describe(AgentEval $eval, EvalCase $case, CaseResult $result): string
    {
        $id = sprintf('%-'.self::IdWidth.'s', $case->id);

        if ($result->error !== null) {
            return sprintf('%s  ERROR: %s', $id, $result->error);
        }

        if ($result->failureReason !== null) {
            return sprintf('%s  NOT VALID: %-'.($this->marksWidth($eval) - 11).'s  %6d  %6d', $id, $result->failureReason, $result->inputTokens, $result->outputTokens);
        }

        $marks = array_map(function (string $field) use ($result): string {
            $check = $result->check($field);

            return sprintf('%-'.$this->width($field).'s', $check === null ? '-' : ($check->passed ? 'ok' : 'FAIL'));
        }, $eval->fields());

        return sprintf('%s  %s  %6d  %6d', $id, implode('  ', $marks), $result->inputTokens, $result->outputTokens);
    }

    /**
     * One line for each check that failed and each answer that the app refused: what the eval expected and
     * what the model wrote.
     */
    private function failures(RunSummary $summary): void
    {
        $lines = [];

        foreach ($summary->results as $result) {
            if ($result->failureReason !== null) {
                $lines[] = sprintf('%s  the answer is not valid: %s', $result->caseId, $result->failureReason);
            }

            foreach ($result->failedChecks() as $check) {
                $lines[] = sprintf('%s  %s: expected %s, got %s', $result->caseId, $check->field, json_encode($check->expected), json_encode($check->actual));
            }
        }

        if ($lines === []) {
            return;
        }

        $this->line('Failed checks:');

        foreach ($lines as $line) {
            $this->line('  '.$line);
        }

        $this->newLine();
    }

    /**
     * "category: 38/38 (100.0%). priority: 33/38 (86.8%). ..."
     */
    private function fieldScores(RunSummary $summary): string
    {
        $parts = [];

        foreach ($summary->fieldScores() as $field => $score) {
            $parts[] = sprintf('%s: %d/%d (%s)', $field, $score['correct'], $score['scored'], $this->percent($score['correct'], $score['scored']));
        }

        return implode('. ', $parts).'.';
    }

    private function percent(int $part, int $whole): string
    {
        return $whole === 0 ? '-' : number_format($part / $whole * 100, 1).'%';
    }

    private function width(string $field): int
    {
        return max(strlen($field), 4);
    }

    private function marksWidth(AgentEval $eval): int
    {
        $fields = $eval->fields();

        return array_sum(array_map(fn (string $field): int => $this->width($field), $fields)) + 2 * (count($fields) - 1);
    }
}
