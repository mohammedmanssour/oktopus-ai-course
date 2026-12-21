<?php

namespace Modules\Support\Data;

use Laravel\Ai\Responses\AgentResponse as SdkAgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Step;
use Modules\Ai\Context\LimitedRuns;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * What every answer of an agent carries, whatever the agent returns: the model that answered and what the
 * AI provider counted for it.
 */
class AgentResponseMetaData
{
    use AsDTO;

    /** The model that answered, as the AI provider names it. */
    public string $model;

    /** The tokens the model read, in all steps: the instructions, the prompt, and the tool calls and results. */
    public int $input_tokens;

    /** The tokens the model wrote, in all steps. */
    public int $output_tokens;

    /**
     * The input tokens that the AI provider read from the prompt cache, in all steps: a part of input_tokens, with
     * its own price (ADR 0025). Null when the AI provider did not report it.
     */
    public ?int $cache_read_tokens = null;

    /** The input tokens that the AI provider wrote to the prompt cache, in all steps: a part of input_tokens. */
    public ?int $cache_write_tokens = null;

    /**
     * False when the answer stopped at a limit: the output limit, in the middle of the text, or the step limit or
     * the context limit, before the model read everything it asked for. The app shows such an answer as partial.
     */
    public bool $is_complete;

    /** The requests to the AI provider that the answer took: one, plus one for each round of tool calls. */
    public int $steps = 1;

    /** The tool calls of the model, in all steps. */
    public int $tool_calls = 0;

    /** True when the run used the last step that the agent permits: the model had no tool on that step. */
    public bool $reached_step_limit = false;

    /** True when LimitContext ended the run at the context limit: the model had no tool on that step (ADR 0022). */
    public bool $reached_context_limit = false;

    /**
     * The id of the run, as the SDK gives it. The context inspector stores each step of the run with this id, so
     * `php artisan ai:context:show` prints the steps of the run of a log line. Null for a meta that no run wrote.
     */
    public ?string $invocation_id = null;

    /**
     * The step limit of the agent tells this object where the limit is: the response of the SDK does not say it.
     * Without it, only a last step that ended with tool calls counts as the limit: the SDK refused those calls.
     */
    public static function fromAgentResponse(SdkAgentResponse $response, ?int $maxSteps = null): static
    {
        $steps = max(1, $response->steps->count());
        $reachedStepLimit = $response->steps->last()?->finishReason === FinishReason::ToolCalls
            || ($maxSteps !== null && $steps >= $maxSteps);
        $reachedContextLimit = app(LimitedRuns::class)->has($response->invocationId);

        return static::fromArray([
            'model' => $response->meta->model,
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
            'cache_read_tokens' => $response->usage->cacheReadInputTokens,
            'cache_write_tokens' => $response->usage->cacheWriteInputTokens,
            'is_complete' => ! $reachedStepLimit && ! $reachedContextLimit
                && $response->steps->doesntContain(fn (Step $step): bool => $step->finishReason === FinishReason::Length),
            'steps' => $steps,
            'tool_calls' => $response->toolCalls->count(),
            'reached_step_limit' => $reachedStepLimit,
            'reached_context_limit' => $reachedContextLimit,
            'invocation_id' => $response->invocationId,
        ]);
    }
}
