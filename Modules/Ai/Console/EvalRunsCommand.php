<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Ai\Console\Concerns\FormatsScores;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Evals\Scorer;
use Modules\Ai\Models\EvalRun;

/**
 * Lists the stored runs of one eval, the newest first: one line for each run, with what was measured and the
 * score of each field, the tokens, and the cost. The table is the history of the decisions about the
 * instructions, the schema, and the model of a feature. Two lines compare only when the dataset version is
 * the same.
 */
#[Signature('ai:eval:runs
    {eval : The name of the eval, such as triage}
    {--last=10 : The number of runs to show, the newest first}')]
#[Description('Show the stored runs of an eval, the newest first: the versions, the model, the score of each field, the tokens, the cost, and the note.')]
class EvalRunsCommand extends Command
{
    use FormatsScores;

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

        $last = $this->option('last');

        if (! ctype_digit((string) $last) || (int) $last === 0) {
            $this->error('The number of runs must be a number above zero.');

            return self::FAILURE;
        }

        $runs = EvalRun::query()->where('eval', $name)->latest('id')->limit((int) $last)->get();

        if ($runs->isEmpty()) {
            $this->info(sprintf('No run of the eval %s is stored. Run it with ai:eval %s.', $name, $name));

            return self::SUCCESS;
        }

        $fields = array_map(fn (Scorer $scorer): string => $scorer->name(), $eval->scorers());
        $format = '%4s  %-16s  %-12s  %-8s  %-18s  %-14s  '.implode('  ', array_map(fn (string $field): string => '%-'.$this->width($field).'s', $fields)).'  %7s  %7s  %8s  %8s  %s';

        $this->line(sprintf($format, 'Run', 'Date', 'Instructions', 'Dataset', 'Model', 'Score', ...$fields, ...['Input', 'Output', 'Duration', 'Cost', 'Note']));

        foreach ($runs as $run) {
            $this->line(sprintf(
                $format,
                $run->id,
                $run->created_at?->format('Y-m-d H:i'),
                $run->instructions_version,
                $run->dataset_version,
                $run->model,
                $this->score($run),
                ...array_map(fn (string $field): string => $this->percent($run->scores[$field]['correct'] ?? 0, $run->scores[$field]['scored'] ?? 0), $fields),
                ...[
                    number_format($run->input_tokens),
                    number_format($run->output_tokens),
                    number_format($run->duration_ms / 1000, 1).' s',
                    $run->cost_usd === null ? '-' : $this->usd($run->cost_usd),
                    $run->note ?? '',
                ],
            ));
        }

        return self::SUCCESS;
    }

    /**
     * "36/38 (94.7%)", with a mark for a run that did not run each case or that lost cases to errors.
     */
    private function score(EvalRun $run): string
    {
        $score = sprintf('%d/%d (%s)', $run->passed, $run->answered, $this->percent($run->passed, $run->answered));

        if ($run->status === EvalRunStatus::StoppedAtLimit) {
            return $score.' *';
        }

        return $run->errors > 0 ? $score.' !' : $score;
    }

    private function width(string $field): int
    {
        return max(strlen($field), 6);
    }
}
