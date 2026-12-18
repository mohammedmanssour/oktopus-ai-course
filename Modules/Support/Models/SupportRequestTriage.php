<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Support\database\factories\SupportRequestTriageFactory;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;

/**
 * A triage: what the model wrote about one support request, after the checks of the app. It tells an admin
 * which support request to read first. It changes nothing in the support request.
 *
 * A failed triage is a run where no answer of the model passed the checks, or a queued run that got no answer
 * at all. It has the reason and no category, priority, language, summary, safety flag or amounts: each of these
 * is null.
 *
 * @property int $id
 * @property int $support_request_id
 * @property TriageStatus $status
 * @property ?TriageFailureReason $failure_reason why the last answer failed: null for a completed triage
 * @property ?list<string> $failed_fields the names of the fields of the last answer that failed, without their values
 * @property int $attempts the requests to the AI provider for this triage: 2 after a retry. For a queued run that got no answer: the tries of its job
 * @property ?SupportRequestCategory $category
 * @property ?SupportRequestPriority $priority urgent for each safety report: code sets it, not the model
 * @property ?string $language the language of the writer, as an ISO 639-1 code
 * @property ?string $summary one sentence of the model about the text of the writer: show it as plain text
 * @property ?bool $is_safety_report
 * @property ?list<array{value: int, currency: ?string, label: string}> $amounts the amounts that the writer states, in minor units: not the amounts that Oktopus recorded
 * @property ?string $model the model that answered, as the AI provider names it; null when no model answered
 * @property int $input_tokens the sum of all the requests of this triage
 * @property int $output_tokens the sum of all the requests of this triage
 * @property string $instructions_version the version of the instructions of SupportRequestTriageAgent that wrote it
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read SupportRequest $supportRequest
 */
class SupportRequestTriage extends Model
{
    /** @use HasFactory<SupportRequestTriageFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'support_request_id',
        'status',
        'failure_reason',
        'failed_fields',
        'attempts',
        'category',
        'priority',
        'language',
        'summary',
        'is_safety_report',
        'amounts',
        'model',
        'input_tokens',
        'output_tokens',
        'instructions_version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TriageStatus::class,
            'failure_reason' => TriageFailureReason::class,
            'failed_fields' => 'array',
            'category' => SupportRequestCategory::class,
            'priority' => SupportRequestPriority::class,
            'is_safety_report' => 'boolean',
            'amounts' => 'array',
        ];
    }

    /**
     * @return BelongsTo<SupportRequest, $this>
     */
    public function supportRequest(): BelongsTo
    {
        return $this->belongsTo(SupportRequest::class);
    }

    protected static function newFactory(): SupportRequestTriageFactory
    {
        return SupportRequestTriageFactory::new();
    }
}
