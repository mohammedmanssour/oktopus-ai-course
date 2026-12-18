<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Support\database\factories\SupportRequestDraftFactory;
use Modules\Support\Enums\DraftFailureReason;
use Modules\Support\Enums\DraftStatus;
use Modules\Users\Models\User;

/**
 * A draft answer: what the model wrote for one support request. No admin has checked it, and the app never sends it.
 *
 * The run that writes it is on the queue, so the row exists first: pending and without text. A completed draft
 * has the text and what wrote it. A failed draft has the reason and no text.
 *
 * @property int $id
 * @property int $support_request_id
 * @property int $admin_id the admin who asked for the draft answer
 * @property DraftStatus $status
 * @property ?DraftFailureReason $failure_reason why a failed draft has no text
 * @property ?string $invocation_id the id of the run: in each broadcast event of a queued run, and in the rows of the context inspector; null for a draft that no run wrote
 * @property ?string $text null until the run ends
 * @property ?bool $is_complete false when the text stopped at a limit; null until the run ends
 * @property ?string $model the model that answered, as the AI provider names it; null until the run ends
 * @property ?int $input_tokens
 * @property ?int $output_tokens
 * @property string $instructions_version the version of the instructions of SupportAgent that wrote it
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read SupportRequest $supportRequest
 * @property-read User $admin
 */
class SupportRequestDraft extends Model
{
    /** @use HasFactory<SupportRequestDraftFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'support_request_id',
        'admin_id',
        'status',
        'failure_reason',
        'invocation_id',
        'text',
        'is_complete',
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
            'status' => DraftStatus::class,
            'failure_reason' => DraftFailureReason::class,
            'is_complete' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<SupportRequest, $this>
     */
    public function supportRequest(): BelongsTo
    {
        return $this->belongsTo(SupportRequest::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    protected static function newFactory(): SupportRequestDraftFactory
    {
        return SupportRequestDraftFactory::new();
    }
}
