<?php

namespace Modules\Ai\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\database\factories\ContextStepFactory;

/**
 * One step of one run of an agent, as the context inspector recorded it (InspectContext, ADR 0018). The rows of
 * one run have the same `invocation_id`. A step that failed has the class of the exception in `error`, and no
 * tokens. A run that the client stopped has a row for each step that ended.
 *
 * The row has sizes and names, and no question, no answer, and no tool result. The scheduler prunes the rows
 * after `inspector.keep_days`.
 *
 * @property int $id
 * @property string $invocation_id the id of the run: the same id as the response of the agent
 * @property ?string $conversation_id the id of the conversation of the run; null for a run with no conversation
 * @property ?int $turn the number of the turn of the conversation, from 1
 * @property int $step the number of the step in the run, from 1
 * @property string $agent the class of the agent
 * @property ?int $user_id the user whose data the tools read; null for an agent without a user
 * @property ?string $channel the app of the run, `user-app` or `driver-app`; null for an agent without a channel
 * @property ?string $task what the run writes, `answer` or `draft`; null for an agent without a task
 * @property string $model
 * @property bool $is_final_step true for the last step that the step limit permits
 * @property bool $limited true when LimitContext ended the run in this step, at the context limit
 * @property int $removed_characters the characters of the history that CompactConversation removed from this step
 * @property ?int $summary_through_turn the last turn that the conversation summary of this step covers, or null
 * @property ?string $finish_reason why the model stopped: `tool_calls`, `stop`, `length`; null for a step that failed
 * @property ?string $error the class of the exception of a step that failed
 * @property int $input_tokens
 * @property int $output_tokens
 * @property ?int $cache_read_tokens
 * @property ?int $cache_write_tokens
 * @property int $duration_ms the time from the start of the step to its response, as the inspector measured it
 * @property list<string> $tools_offered the names of the tools that the model had in the step
 * @property list<string> $tool_calls the names of the tools that the model called, one for each call
 * @property array<string, mixed> $sizes the characters of each part of the context (ContextSizes::toArray())
 * @property ?Carbon $created_at
 */
class ContextStep extends Model
{
    /** @use HasFactory<ContextStepFactory> */
    use HasFactory,
        MassPrunable;

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'invocation_id',
        'conversation_id',
        'turn',
        'step',
        'agent',
        'user_id',
        'channel',
        'task',
        'model',
        'is_final_step',
        'limited',
        'removed_characters',
        'summary_through_turn',
        'finish_reason',
        'error',
        'input_tokens',
        'output_tokens',
        'cache_read_tokens',
        'cache_write_tokens',
        'duration_ms',
        'tools_offered',
        'tool_calls',
        'sizes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_final_step' => 'boolean',
            'limited' => 'boolean',
            'removed_characters' => 'integer',
            'summary_through_turn' => 'integer',
            'tools_offered' => 'array',
            'tool_calls' => 'array',
            'sizes' => 'array',
        ];
    }

    /**
     * The rows older than the period that the inspector keeps.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays((int) config('inspector.keep_days')));
    }

    public function contextSizes(): ContextSizes
    {
        return ContextSizes::fromArray($this->sizes);
    }

    /**
     * The share of each part of the context in the input tokens of this step: an estimate from the characters.
     *
     * @return array<string, int>
     */
    public function estimatedTokens(): array
    {
        return $this->contextSizes()->estimatedTokens($this->input_tokens);
    }

    protected static function newFactory(): ContextStepFactory
    {
        return ContextStepFactory::new();
    }
}
