<?php

namespace Modules\Ai\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Modules\Ai\database\factories\EvalRunFactory;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\FieldScore;

/**
 * One run of an eval: what was measured, the scores, the tokens, and the duration. A score without its
 * inputs is a number; two runs compare only when the instructions version, the dataset version, and the
 * model are known. The cases of the run are in eval_case_results.
 *
 * The run is a measurement. It changes nothing in the data of a feature.
 *
 * @property int $id
 * @property string $eval the name of the eval: `triage`
 * @property ?string $note why the person ran it: `without the examples of high`
 * @property EvalRunStatus $status
 * @property string $model the model that answered, as the AI provider names it
 * @property string $instructions_version the version of the instructions of the agent, with its output schema
 * @property string $dataset_version the version of the dataset file
 * @property int $cases the cases that the run took
 * @property int $answered the cases with an answer: passed, failed, or not valid
 * @property int $passed the cases with each scored field correct
 * @property int $not_valid the cases whose answer the app refused
 * @property int $errors the cases without an answer, because of an error of the AI provider
 * @property array<string, array{correct: int, scored: int}> $scores for each field: the answers with the field correct, and the answers that score it
 * @property int $input_tokens the sum of each answer of the run
 * @property int $output_tokens the sum of each answer of the run
 * @property ?int $cache_read_tokens the input tokens read from the prompt cache: a part of input_tokens; null before the column existed
 * @property ?int $cache_write_tokens the input tokens written to the prompt cache: a part of input_tokens; null before the column existed
 * @property ?float $cost_usd the cost of the run in USD, from the prices of the day of the run; null for a run stored before the price table existed
 * @property int $duration_ms from the first request to the last answer
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Collection<int, EvalCaseResult> $caseResults
 */
class EvalRun extends Model
{
    /** @use HasFactory<EvalRunFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'eval',
        'note',
        'status',
        'model',
        'instructions_version',
        'dataset_version',
        'cases',
        'answered',
        'passed',
        'not_valid',
        'errors',
        'scores',
        'input_tokens',
        'output_tokens',
        'cache_read_tokens',
        'cache_write_tokens',
        'cost_usd',
        'duration_ms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EvalRunStatus::class,
            'scores' => 'array',
            'cost_usd' => 'float',
        ];
    }

    /**
     * @return HasMany<EvalCaseResult, $this>
     */
    public function caseResults(): HasMany
    {
        return $this->hasMany(EvalCaseResult::class);
    }

    /**
     * The share of the cases with an answer that passed, from 0 to 1. Null when no case has an answer.
     */
    public function score(): ?float
    {
        return $this->answered === 0 ? null : $this->passed / $this->answered;
    }

    /**
     * The stored score of each field, in the sequence of the fields of the eval.
     *
     * @return SupportCollection<int, FieldScore>
     */
    public function fieldScores(): SupportCollection
    {
        return SupportCollection::make($this->scores)
            ->map(fn (array $score, string $field): FieldScore => new FieldScore($field, $score['correct'], $score['scored']))
            ->values();
    }

    protected static function newFactory(): EvalRunFactory
    {
        return EvalRunFactory::new();
    }
}
