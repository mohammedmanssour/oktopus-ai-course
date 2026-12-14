<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Evals\EvalRunner;
use Modules\Ai\Evals\RunReport;

/**
 * Runs one eval: one request to the AI provider for each case of its dataset, a score for each scored field,
 * and the scores of the run. EvalRunner runs the cases, and RunReport makes each line of the output. Each request costs money, so the command states the number of requests and asks before it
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

    public function __construct(
        private readonly EvalRegistry $evals,
        private readonly EvalRunner $runner,
    ) {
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

        $pending = $this->runner->prepare($eval)
            ->usingModel($this->option('model'))
            ->limit($limit === null ? null : (int) $limit);

        if (! $this->confirmToProceed(sprintf('This makes %d requests to the AI provider.', $pending->cases()->count()), fn (): bool => true)) {
            return self::FAILURE;
        }

        $report = new RunReport($eval->scorers());

        $this->line($report->header());

        $run = $pending
            ->onCaseEnd(fn (CaseResult $result) => $this->line($report->caseLine($result)))
            ->run();

        $summary = $run->summary();

        $this->newLine();

        foreach ($report->failures($summary) as $line) {
            $this->line($line);
        }

        $this->line($report->totals($summary));
        $this->line($report->fieldScores($summary));
        $this->line($report->usage($summary, $run->durationMs / 1000));

        return $summary->errors() === 0 ? self::SUCCESS : self::FAILURE;
    }
}
