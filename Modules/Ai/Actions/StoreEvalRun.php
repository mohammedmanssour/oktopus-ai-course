<?php

namespace Modules\Ai\Actions;

use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\Check;
use Modules\Ai\Evals\RunSummary;
use Modules\Ai\Models\EvalRun;

/**
 * Stores one run of an eval with one row for each of its cases, in one transaction: a run without its cases
 * is a score without its reasons. The run keeps what was measured (the versions and the model), and each case
 * keeps the expected and the actual value of each scored field, the answer of the model, and the id of the run
 * of the agent, whose steps the context inspector recorded. The cost of the run and of each case is in USD, from
 * the prices of the day of the run, and the two counts of the prompt cache (ADR 0025). An embedding model has no prompt
 * cache, so a run of it has no cache counts. Each case keeps its group in the dataset, so ai:eval:show gives the score
 * of each group, also after the dataset changes.
 */
class StoreEvalRun
{
    use AsFake,
        AsObject;

    public function handle(AgentEval $eval, string $model, ?string $note, RunSummary $summary, int $durationMs, EvalRunStatus $status = EvalRunStatus::Completed): EvalRun
    {
        return DB::transaction(function () use ($eval, $model, $note, $summary, $durationMs, $status): EvalRun {
            $run = EvalRun::query()->create([
                'eval' => $eval->name(),
                'note' => $note,
                'status' => $status,
                'model' => $model,
                'instructions_version' => $eval->instructionsVersion(),
                'dataset_version' => $eval->dataset()->version,
                'cases' => $summary->cases(),
                'scored' => $summary->scored(),
                'passed' => $summary->passed(),
                'not_valid' => $summary->notValid(),
                'errors' => $summary->errors(),
                'scores' => $summary->fieldScores(),
                'input_tokens' => $summary->inputTokens(),
                'output_tokens' => $summary->outputTokens(),
                'cache_read_tokens' => $eval->modelKind() === ModelKind::Embedding ? null : $summary->cacheReadTokens(),
                'cache_write_tokens' => $eval->modelKind() === ModelKind::Embedding ? null : $summary->cacheWriteTokens(),
                'cost_usd' => round($summary->costUsd(), 6),
                'duration_ms' => $durationMs,
            ]);

            $groups = [];

            foreach ($eval->dataset()->cases as $case) {
                $groups[$case->id] = $case->group;
            }

            $run->caseResults()->createMany(array_map(fn (CaseResult $result): array => $this->row($result, $groups[$result->caseId] ?? null), $summary->results));

            return $run;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function row(CaseResult $result, ?string $group): array
    {
        return [
            'case_id' => $result->caseId,
            'group' => $group,
            'status' => EvalCaseStatus::of($result),
            'checks' => $result->isScored() && $result->failureReason === null ? array_map(fn (Check $check): array => [
                'field' => $check->field,
                'expected' => $check->expected,
                'actual' => $check->actual,
                'passed' => $check->passed,
            ], $result->checks) : null,
            'answer' => $result->answer,
            'failure_reason' => $result->failureReason,
            'error' => $result->error,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'cache_read_tokens' => $result->cacheReadTokens,
            'cache_write_tokens' => $result->cacheWriteTokens,
            'cost_usd' => round($result->costUsd, 6),
            'duration_ms' => $result->durationMs,
            'first_text_ms' => $result->firstTextMs,
            'invocation_id' => $result->invocationId,
            'steps' => $result->steps,
        ];
    }
}
