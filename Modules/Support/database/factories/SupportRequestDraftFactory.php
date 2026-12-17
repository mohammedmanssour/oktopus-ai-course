<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Support\Enums\DraftFailureReason;
use Modules\Support\Enums\DraftStatus;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Users\Models\User;

/**
 * Makes a complete draft answer to a support request.
 *
 * @extends Factory<SupportRequestDraft>
 */
class SupportRequestDraftFactory extends Factory
{
    protected $model = SupportRequestDraft::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'support_request_id' => SupportRequest::factory(),
            'admin_id' => User::factory(),
            'status' => DraftStatus::Completed,
            'text' => 'The final fare uses the real time of the trip. [ADMIN: compare the predicted time and the real time.]',
            'is_complete' => true,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2664,
            'output_tokens' => 590,
            'instructions_version' => 'a1b2c3d4',
        ];
    }

    /**
     * A draft whose run is on the queue: no text yet, and the id of its broadcast events.
     */
    public function pending(): static
    {
        return $this->state([
            'status' => DraftStatus::Pending,
            'invocation_id' => '019b2a6e-7c1d-7e55-9d0a-3f1c5a8e2b40',
            'text' => null,
            'is_complete' => null,
            'model' => null,
            'input_tokens' => null,
            'output_tokens' => null,
        ]);
    }

    /**
     * A draft whose run failed: the reason, and no text.
     */
    public function failed(DraftFailureReason $reason = DraftFailureReason::ProviderError): static
    {
        return $this->pending()->state(['status' => DraftStatus::Failed, 'failure_reason' => $reason]);
    }
}
