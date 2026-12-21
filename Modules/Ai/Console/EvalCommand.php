<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Modules\Ai\Actions\StoreEvalRun;
use Modules\Ai\Console\Concerns\FormatsScores;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\CostEstimate;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Evals\EvalRunner;
use Modules\Ai\Evals\RunReport;
use Modules\Ai\Support\Pricing;

/**
 * Runs one eval: one request to the AI provider for each case of its dataset, a score for each scored field,
 * and the scores of the run. EvalRunner runs the cases, and RunReport makes each line of the output. Each request
 * costs money, so the command states the number of requests and the estimated cost, and asks before it starts,
 * in each environment: an eval runs on the machine of a developer, where no `production` check protects the
 * budget.
 *
 * The estimate can be wrong. The runner adds the cost of each case and stops before the next request when the
 * sum reaches the limit of a run (evals.max_cost_per_run_usd, or --max-cost). A run that stops is stored with
 * the status stopped_at_limit, and its score covers the cases that ran. The option sets the configuration value
 * for this run: an eval whose case is many requests, such as a conversation, checks the same limit inside a case.
 *
 * An error of the AI provider does not stop the run: its case is not scored, the run continues, and the
 * command exits with a failure code. A run with errors does not decide a change.
 *
 * Each run is stored with its cases (StoreEvalRun), so the team reads the history with ai:eval:runs and one
 * run with ai:eval:show. The note says why the run was made.
 */
#[Signature('ai:eval
    {eval : The name of the eval, such as triage}
    {--model= : The model that answers. Without it: the model of the feature in its configuration}
    {--limit= : The most cases of this run, from the start of the dataset. Without it: each case}
    {--max-cost= : The most this run may cost, in USD. Without it: evals.max_cost_per_run_usd}
    {--note= : Why this run is made, for the history of runs: "without the examples of high"}
    {--force : Run without a question}')]
#[Description('Run an eval: ask the model for each case of its dataset, score the answers, and show the score of each field, the tokens, and the cost.')]
class EvalCommand extends Command
{
    use ConfirmableTrait,
        FormatsScores;

    public function __construct(
        private readonly EvalRegistry $evals,
        private readonly EvalRunner $runner,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(Pricing $pricing): int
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

        $maxCost = $this->option('max-cost') ?? config('evals.max_cost_per_run_usd');

        if (! is_numeric($maxCost) || (float) $maxCost <= 0) {
            $this->error('The cost limit must be a number of USD above zero.');

            return self::FAILURE;
        }

        $maxCost = (float) $maxCost;
        config(['evals.max_cost_per_run_usd' => $maxCost]);
        $model = $eval->model($this->option('model'));

        if (! $pricing->knows($model)) {
            $this->error(sprintf('No price is known for the model %s. Add it to Modules/Ai/config/prices.php before you run an eval with it.', $model));

            return self::FAILURE;
        }

        $pending = $this->runner->prepare($eval)
            ->usingModel($model)
            ->limit($limit === null ? null : (int) $limit)
            ->maxCost($maxCost);

        $cases = $pending->cases()->count();
        $price = $pricing->price($model);
        $estimate = CostEstimate::for($eval, $model, $cases, $pricing);

        $this->line(sprintf(
            'Model: %s. For one million tokens: input %s, output %s, read from the cache %s, written to the cache %s (prices read on %s).',
            $model,
            '$'.number_format($price['input'], 2),
            '$'.number_format($price['output'], 2),
            '$'.number_format($price['cache_read'], 2),
            '$'.number_format($price['cache_write'], 2),
            $price['read_on'],
        ));
        $this->line(sprintf(
            'Estimated cost: %s for %d cases, from %s (%s input and %s output tokens for each case).',
            $this->usd($estimate->usd),
            $estimate->cases,
            $estimate->basis(),
            number_format($estimate->inputTokensPerCase),
            number_format($estimate->outputTokensPerCase),
        ));
        $this->line(sprintf('Cost limit of this run: %s.', $this->usd($maxCost)));

        if (! $this->confirmToProceed(sprintf('This makes %d requests to the AI provider.', $cases), fn (): bool => true)) {
            return self::FAILURE;
        }

        $report = new RunReport($eval->scorers());

        $this->line($report->header());

        $run = $pending
            ->onCaseEnd(fn (CaseResult $result) => $this->line($report->caseLine($result)))
            ->run();

        $summary = $run->summary();

        if ($run->status === EvalRunStatus::StoppedAtLimit) {
            $this->newLine();
            $this->line(sprintf(
                'Stopped at the cost limit: %s after %d of %d cases. The score covers the cases that ran.',
                $this->usd($summary->costUsd()),
                $summary->cases(),
                $cases,
            ));
        }

        $note = $this->option('note');
        $stored = StoreEvalRun::make()->handle($run, $note === null ? null : (string) $note);

        $this->newLine();

        foreach ($report->failures($summary) as $line) {
            $this->line($line);
        }

        $this->line($report->totals($summary));
        $this->line($report->fieldScores($summary));
        $this->line($report->usage($summary, $run->durationMs));

        $times = $report->times($summary);

        if ($times !== null) {
            $this->line($times);
        }

        $this->line(sprintf('Estimated cost: %s. Real cost: %s.', $this->usd($estimate->usd), $this->usd($summary->costUsd())));
        $this->line(sprintf(
            'Stored as run %d: instructions %s, dataset %s, model %s, %s. Read it with ai:eval:show %d.',
            $stored->id,
            $stored->instructions_version,
            $stored->dataset_version,
            $stored->model,
            $run->status === EvalRunStatus::Completed ? 'completed' : 'stopped at the cost limit',
            $stored->id,
        ));

        return $summary->errors() === 0 && $run->status === EvalRunStatus::Completed ? self::SUCCESS : self::FAILURE;
    }
}
