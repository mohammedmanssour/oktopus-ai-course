<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Support\database\factories\SupportRequestTriageFactory;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;

/**
 * A triage: what the model wrote about one support request, after the checks of the app. It tells an admin
 * which support request to read first. It changes nothing in the support request.
 *
 * @property int $id
 * @property int $support_request_id
 * @property SupportRequestCategory $category
 * @property SupportRequestPriority $priority urgent for each safety report: code sets it, not the model
 * @property string $language the language of the writer, as an ISO 639-1 code
 * @property string $summary one sentence of the model about the text of the writer: show it as plain text
 * @property bool $is_safety_report
 * @property list<array{value: int, currency: ?string, label: string}> $amounts the amounts that the writer states, in minor units: not the amounts that Oktopus recorded
 * @property string $model the model that answered, as the AI provider names it
 * @property int $input_tokens
 * @property int $output_tokens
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
