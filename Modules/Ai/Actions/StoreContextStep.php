<?php

namespace Modules\Ai\Actions;

use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\ToolNameResolver;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Models\ContextStep;
use Throwable;

/**
 * Stores one row of the context inspector: one step of a run, with its response or with the exception that
 * ended it. The row takes names and numbers from the step, and never a text.
 */
class StoreContextStep
{
    use AsFake,
        AsObject;

    /**
     * @param  class-string  $agent
     * @param  ?class-string<Throwable>  $error  the exception that ended the step; null for a step with a response
     */
    public function handle(
        PendingStep $step,
        string $agent,
        ?int $userId,
        ContextSizes $sizes,
        int $durationMs,
        ?StepResponse $response = null,
        ?string $error = null,
    ): ContextStep {
        return ContextStep::query()->create([
            'invocation_id' => (string) $step->invocationId,
            'step' => $step->number + 1,
            'agent' => $agent,
            'user_id' => $userId,
            'model' => $step->model,
            'is_final_step' => $step->isFinalStep,
            'finish_reason' => $response?->finishReason->value,
            'error' => $error,
            'input_tokens' => $response?->usage->inputTokens ?? 0,
            'output_tokens' => $response?->usage->outputTokens ?? 0,
            'cache_read_tokens' => $response?->usage->cacheReadInputTokens,
            'cache_write_tokens' => $response?->usage->cacheWriteInputTokens,
            'duration_ms' => $durationMs,
            'tools_offered' => array_values(array_map(ToolNameResolver::resolve(...), $step->tools)),
            'tool_calls' => array_values(array_map(fn (ToolCall $call): string => $call->name, $response === null ? [] : $response->toolCalls)),
            'sizes' => $sizes->toArray(),
        ]);
    }
}
