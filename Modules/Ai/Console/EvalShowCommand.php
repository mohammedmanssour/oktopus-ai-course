<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Modules\Ai\Console\Concerns\FormatsScores;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Evals\FieldScore;
use Modules\Ai\Evals\HasMetrics;
use Modules\Ai\Evals\Metric;
use Modules\Ai\Models\EvalCaseResult;
use Modules\Ai\Models\EvalRun;

/**
 * Shows one stored run: what was measured, the scores, the score of each group of cases, and each case that did not
 * pass, with the expected and the actual value of each wrong field. A failed case is the start of the next change of the
 * instructions, and this command is where the team reads it, also weeks after the run.
 *
 * The metrics of an eval (HasMetrics) are calculated from the stored answers of the cases.
 */
#[Signature('ai:eval:show
    {run : The id of the run, as ai:eval and ai:eval:runs print it}')]
#[Description('Show one stored run of an eval: the versions, the model, the scores, and each case that did not pass.')]
class EvalShowCommand extends Command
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
        $id = (string) $this->argument('run');
        $run = ctype_digit($id) ? EvalRun::query()->find((int) $id) : null;

        if ($run === null) {
            $this->error(sprintf('No run has the id %s. The command ai:eval:runs lists the runs of an eval.', $id));

            return self::FAILURE;
        }

        $this->line(sprintf('Run %d: %s, %s, %s.', $run->id, $run->eval, $run->created_at?->format('Y-m-d H:i:s'), $this->status($run)));

        if ($run->note !== null) {
            $this->line(sprintf('Note: %s', $run->note));
        }

        $this->line(sprintf('Instructions: %s. Dataset: %s. Model: %s.', $run->instructions_version, $run->dataset_version, $run->model));
        $this->line($this->countsLine($run->cases, $run->answered, $run->passed, $run->not_valid, $run->errors));
        $this->line($this->fieldScoresLine($run->fieldScores()));
        $metrics = $this->metricsLine($this->metrics($run, $run->caseResults()->orderBy('id')->get()));

        if ($metrics !== '') {
            $this->line($metrics);
        }

        $this->groupScores($run);
        $this->line($this->tokensLine($run->input_tokens, $run->output_tokens, $run->duration_ms, $run->cost_usd, $run->cache_read_tokens, $run->cache_write_tokens));

        $cases = $run->caseResults()->orderBy('id')->get(['first_text_ms', 'duration_ms']);

        $times = $this->timesLine(
            array_values($cases->map(fn (EvalCaseResult $case): ?int => $case->first_text_ms)->all()),
            array_values($cases->map(fn (EvalCaseResult $case): int => $case->duration_ms)->all()),
        );

        if ($times !== null) {
            $this->line($times);
        }

        if ($run->errors > 0) {
            $this->line('A run with provider errors does not decide a change: its score covers fewer cases than the dataset has.');
        }

        $this->cases($run);
        $this->turns($run);

        return self::SUCCESS;
    }

    /**
     * One line for each group of the stored cases, when the cases have groups: the cases that passed among the cases
     * with an answer, and the score of each field among the checks of the group.
     */
    private function groupScores(EvalRun $run): void
    {
        $cases = $run->caseResults()->whereNotNull('group')->orderBy('id')->get();

        if ($cases->isEmpty()) {
            return;
        }

        $this->line('Scores of each group:');

        foreach ($cases->groupBy('group') as $group => $results) {
            $scores = [];

            foreach ($results as $result) {
                foreach ($result->checks ?? [] as $check) {
                    $scores[$check['field']] ??= ['correct' => 0, 'scored' => 0];
                    $scores[$check['field']]['scored']++;
                    $scores[$check['field']]['correct'] += $check['passed'] ? 1 : 0;
                }
            }

            $this->line($this->groupLine(
                (string) $group,
                $results->count(),
                $results->filter(fn (EvalCaseResult $result): bool => $result->status !== EvalCaseStatus::Error)->count(),
                $results->filter(fn (EvalCaseResult $result): bool => $result->status === EvalCaseStatus::Passed)->count(),
                Collection::make($scores)->map(fn (array $score, string $field): FieldScore => new FieldScore($field, $score['correct'], $score['scored'])),
                $this->metrics($run, $results),
            ));
        }
    }

    /**
     * The metrics of these cases, or none when the eval has no metrics or is not in the registry now.
     *
     * @param  Collection<int, EvalCaseResult>  $results
     * @return list<Metric>
     */
    private function metrics(EvalRun $run, Collection $results): array
    {
        $eval = $this->evals->find($run->eval);

        return $eval instanceof HasMetrics
            ? $eval->metrics(array_values($results->map(fn (EvalCaseResult $result): ?array => $result->answer)->all()))
            : [];
    }

    /**
     * One line for each case that did not pass: a wrong field with its two values, the reason the app refused
     * the answer, or the error of the AI provider.
     */
    private function cases(EvalRun $run): void
    {
        $results = $run->caseResults()->where('status', '!=', EvalCaseStatus::Passed)->orderBy('id')->get();

        $this->newLine();

        if ($results->isEmpty()) {
            $this->line('Each case passed.');

            return;
        }

        $this->line('Cases that did not pass:');

        foreach ($results as $result) {
            foreach ($this->describe($result) as $line) {
                $this->line(sprintf('  %-30s  %s', $result->case_id, $line));
            }

            if ($result->invocation_id !== null) {
                $this->line(sprintf('  %-30s  %s. Read its steps with ai:context:show %s.', '', $this->steps($result->steps), $result->invocation_id));
            }
        }
    }

    /**
     * The turns of each case that is a conversation: an eval that runs a conversation stores the tokens of each
     * turn in the answer of the case, with the id of the conversation.
     */
    private function turns(EvalRun $run): void
    {
        $format = '  %4s  %5s  %10s  %8s  %6s  %6s  %5s';

        foreach ($run->caseResults()->orderBy('id')->get() as $result) {
            $turns = $result->answer['turns'] ?? null;

            if (! is_array($turns) || $turns === []) {
                continue;
            }

            $this->newLine();
            $this->line(sprintf(
                'Turns of %s: the last turn is %d%s.',
                $result->case_id,
                count($turns),
                isset($result->answer['stop']) ? sprintf(', and the conversation stopped with the state %s', $result->answer['stop']) : '',
            ));
            $this->line(sprintf($format, 'Turn', 'Steps', 'First step', 'Input', 'Cached', 'Output', 'Limit'));

            foreach ($turns as $turn) {
                $this->line(sprintf(
                    $format,
                    $turn['turn'],
                    $turn['steps'].(($turn['is_complete'] ?? true) ? '' : '!'),
                    number_format((int) $turn['first_step_input_tokens']),
                    number_format((int) $turn['input_tokens']),
                    isset($turn['cache_read_tokens']) ? $this->percent((int) $turn['cache_read_tokens'], (int) $turn['input_tokens']) : '-',
                    number_format((int) $turn['output_tokens']),
                    number_format((float) ($turn['context_share'] ?? 0) * 100).'%',
                ));
            }

            if (isset($result->answer['conversation_id'])) {
                $this->line(sprintf('  Read the context of each turn with ai:context:conversation %s.', $result->answer['conversation_id']));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function describe(EvalCaseResult $result): array
    {
        return match ($result->status) {
            EvalCaseStatus::Error => [sprintf('ERROR: %s', $result->error)],
            EvalCaseStatus::NotValid => [sprintf('the answer is not valid: %s', $result->failure_reason)],
            default => array_map(
                fn (array $check): string => sprintf('%s: expected %s, got %s', $check['field'], json_encode($check['expected']), json_encode($check['actual'])),
                $result->failedChecks(),
            ),
        };
    }

    private function steps(?int $steps): string
    {
        return $steps === 1 ? '1 step' : sprintf('%s steps', $steps ?? 'unknown');
    }

    private function status(EvalRun $run): string
    {
        return match ($run->status) {
            EvalRunStatus::Completed => 'completed',
            EvalRunStatus::StoppedAtLimit => 'stopped at the cost limit',
        };
    }
}
