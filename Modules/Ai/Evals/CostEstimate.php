<?php

namespace Modules\Ai\Evals;

use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Exceptions\ModelPriceUnknownException;
use Modules\Ai\Models\EvalRun;
use Modules\Ai\Support\Pricing;

/**
 * The cost in USD that a run of an eval is expected to have, before its first request: the number of cases,
 * multiplied by the mean tokens of one case, multiplied by the prices of the model.
 *
 * The mean tokens come from the last completed run of the same eval. The first run of an eval uses the tokens
 * of the configuration (evals.first_run_tokens). The estimate is information for the person who says yes; the
 * cost limit of the run is the control, because a new model or a new dataset makes the estimate wrong.
 *
 * An eval of an embedding model has input tokens only, at the one price of its table. Its first run uses the input
 * tokens of the configuration, so its estimate is high. A repeated question reads its vector from the cache and has 0
 * tokens, so after a run that read each question from the cache, the estimate is $0.
 *
 * The mean tokens of the last run include its tokens read from the prompt cache and written to it, each at its
 * price (ADR 0025). A run stored before the cache columns existed, and the first run, count each input token at the
 * input price: the estimate is then high, not low.
 */
final class CostEstimate
{
    private function __construct(
        public readonly float $usd,
        public readonly int $cases,
        public readonly int $inputTokensPerCase,
        public readonly int $outputTokensPerCase,
        public readonly ?int $fromRunId,
    ) {}

    /**
     * @throws ModelPriceUnknownException when the table of the kind of the eval has no price for the model
     */
    public static function for(AgentEval $eval, string $model, int $cases, Pricing $pricing): self
    {
        $last = EvalRun::query()
            ->where('eval', $eval::name())
            ->where('status', EvalRunStatus::Completed)
            ->where('answered', '>', 0)
            ->latest('id')
            ->first();

        if ($last === null) {
            $inputTokens = (int) config('evals.first_run_tokens.input');
            $outputTokens = (int) config('evals.first_run_tokens.output');
            $cacheReadTokens = $cacheWriteTokens = null;
        } else {
            $inputTokens = (int) round($last->input_tokens / $last->answered);
            $outputTokens = (int) round($last->output_tokens / $last->answered);
            $cacheReadTokens = $last->cache_read_tokens === null ? null : (int) round($last->cache_read_tokens / $last->answered);
            $cacheWriteTokens = $last->cache_write_tokens === null ? null : (int) round($last->cache_write_tokens / $last->answered);
        }

        return new self(
            $cases * $pricing->costFor($eval->modelKind(), $model, $inputTokens, $outputTokens, $cacheReadTokens, $cacheWriteTokens),
            $cases,
            $inputTokens,
            $outputTokens,
            $last?->id,
        );
    }

    /**
     * Where the mean tokens come from: "the mean tokens of run 2" or "the first-run tokens of the configuration".
     */
    public function basis(): string
    {
        return $this->fromRunId === null
            ? 'the first-run tokens of the configuration'
            : sprintf('the mean tokens of run %d', $this->fromRunId);
    }
}
