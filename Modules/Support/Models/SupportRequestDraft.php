<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Support\database\factories\SupportRequestDraftFactory;
use Modules\Users\Models\User;

/**
 * A draft answer: what the model wrote for one support request. No admin has checked it, and the app never sends it.
 *
 * @property int $id
 * @property int $support_request_id
 * @property int $admin_id the admin who asked for the draft answer
 * @property string $text
 * @property bool $is_complete false when the text stopped at the output limit, in the middle
 * @property string $model the model that answered, as the AI provider names it
 * @property int $input_tokens
 * @property int $output_tokens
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
