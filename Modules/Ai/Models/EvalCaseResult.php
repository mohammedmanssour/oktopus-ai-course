<?php

namespace Modules\Ai\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Ai\database\factories\EvalCaseResultFactory;
use Modules\Ai\Enums\EvalCaseStatus;

/**
 * What one case gave in one run of an eval: the checks, the answer of the model, the tokens, and the
 * duration. The answer is text from a model about the text of a case: show it as plain text, and give the
 * table the rules of the data that the dataset holds.
 *
 * @property int $id
 * @property int $eval_run_id
 * @property string $case_id the id of the case in the dataset: `demo-18`
 * @property ?string $group the group of the case in its dataset: `answered`; null for a dataset with no groups
 * @property EvalCaseStatus $status
 * @property ?list<array{field: string, expected: mixed, actual: mixed, passed: bool}> $checks one for each scored field; null when there was no answer to score
 * @property ?array<string, mixed> $answer what the model wrote, as the eval reads it; null when the app refused the answer or the AI provider did not answer
 * @property ?string $failure_reason why the app refused the answer
 * @property ?string $error the error of the AI provider
 * @property ?string $invocation_id the id of the run of the agent: ai:context:show prints its steps; null without an answer
 * @property ?int $steps the requests to the AI provider that the answer took; null without an answer
 * @property int $input_tokens
 * @property int $output_tokens
 * @property ?int $cache_read_tokens the input tokens read from the prompt cache: a part of input_tokens; null before the column existed
 * @property ?int $cache_write_tokens the input tokens written to the prompt cache: a part of input_tokens; null before the column existed
 * @property ?float $cost_usd the cost of the request in USD; null for a case stored before the price table existed
 * @property int $duration_ms the time of the request to the AI provider
 * @property ?int $first_text_ms the time to the first text of the answer, for an eval that reads a stream; null for another eval
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read EvalRun $run
 */
class EvalCaseResult extends Model
{
    /** @use HasFactory<EvalCaseResultFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'eval_run_id',
        'case_id',
        'group',
        'status',
        'checks',
        'answer',
        'failure_reason',
        'error',
        'invocation_id',
        'steps',
        'input_tokens',
        'output_tokens',
        'cache_read_tokens',
        'cache_write_tokens',
        'cost_usd',
        'duration_ms',
        'first_text_ms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EvalCaseStatus::class,
            'checks' => 'array',
            'answer' => 'array',
            'cost_usd' => 'float',
        ];
    }

    /**
     * @return BelongsTo<EvalRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(EvalRun::class, 'eval_run_id');
    }

    /**
     * The checks whose value is wrong.
     *
     * @return list<array{field: string, expected: mixed, actual: mixed, passed: bool}>
     */
    public function failedChecks(): array
    {
        return array_values(array_filter($this->checks ?? [], fn (array $check): bool => ! $check['passed']));
    }

    protected static function newFactory(): EvalCaseResultFactory
    {
        return EvalCaseResultFactory::new();
    }
}
