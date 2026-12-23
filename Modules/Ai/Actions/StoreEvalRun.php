<?php

namespace Modules\Ai\Actions;

use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Enums\CaseStatus;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\FieldScore;
use Modules\Ai\Evals\RunResult;
use Modules\Ai\Evals\Score;
use Modules\Ai\Models\EvalRun;

/**
 * Stores one run of an eval with one row for each of its cases, in one transaction: a run without its cases
 * is a score without its reasons. The run keeps what was measured (the versions and the model), and each case
 * keeps the expected and the actual value of each scored field, the answer of the model, and the id of the run
 * of the agent, whose steps the context inspector recorded. The cost of the run and of each case is in USD, from
 * the prices of the day of the run, and the two counts of the prompt cache (ADR 0025). An embedding model has no prompt
 * cache, so a run of it has no cache counts. Each case keeps its group in the dataset, so ai:eval:show gives the score
 * of each group, also after the dataset changes. A run that stopped at its cost limit is stored with that status
 * (RunResult::$status).
 */
class StoreEvalRun
{
    use AsFake,
        AsObject;

    public function handle(RunResult $result, ?string $note): EvalRun
    {
        return DB::transaction(function () use ($result, $note): EvalRun {
            $summary = $result->summary();

            $run = EvalRun::query()->create([
                'eval' => $result->eval::name(),
                'note' => $note,
                'status' => $result->status,
                'model' => $result->model,
                'instructions_version' => $result->eval->instructionsVersion(),
                'dataset_version' => $result->eval->dataset()->version,
                'cases' => $summary->cases(),
                'answered' => $summary->answered(),
                'passed' => $summary->passed(),
                'not_valid' => $summary->notValid(),
                'errors' => $summary->errors(),
                'scores' => $summary->fieldScores()->mapWithKeys(fn (FieldScore $score): array => [$score->field => ['correct' => $score->correct, 'scored' => $score->scored]])->all(),
                'input_tokens' => $summary->inputTokens(),
                'output_tokens' => $summary->outputTokens(),
                'cache_read_tokens' => $result->eval->modelKind() === ModelKind::Embedding ? null : $summary->cacheReadTokens(),
                'cache_write_tokens' => $result->eval->modelKind() === ModelKind::Embedding ? null : $summary->cacheWriteTokens(),
                'cost_usd' => round($summary->costUsd(), 6),
                'duration_ms' => $result->durationMs,
            ]);

            $run->caseResults()->createMany($result->results->map($this->row(...))->all());

            return $run;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function row(CaseResult $result): array
    {
        return [
            'case_id' => $result->case->id,
            'group' => $result->case->group,
            'status' => EvalCaseStatus::of($result),
            'checks' => $result->status() === CaseStatus::Accepted ? $result->scores->map(fn (Score $score): array => [
                'field' => $score->name,
                'expected' => $score->expected,
                'actual' => $score->output,
                'passed' => $score->passed,
            ])->all() : null,
            'answer' => $result->output->value,
            'failure_reason' => $result->output->failureReason,
            'error' => $result->output->error,
            'input_tokens' => $result->output->inputTokens,
            'output_tokens' => $result->output->outputTokens,
            'cache_read_tokens' => $result->output->cacheReadTokens,
            'cache_write_tokens' => $result->output->cacheWriteTokens,
            'cost_usd' => round($result->costUsd, 6),
            'duration_ms' => $result->durationMs,
            'first_text_ms' => $result->output->firstTextMs,
            'invocation_id' => $result->output->invocationId,
            'steps' => $result->output->steps,
        ];
    }
}
