<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;

/**
 * Stores a failed triage for a queued run that got no answer of the model, with the reason (ADR 0017). The
 * queued listener calls it after its last try (TriageNewSupportRequest).
 *
 * Without this row, the support request has no triage, and nothing says why. With it, the list of the admin
 * shows a failed triage with a reason, and the admin knows that Oktopus tried.
 *
 * The row has no model and zero tokens: no model answered, and the AI provider billed nothing. `attempts` is the
 * count of tries of the job. An answer that is not valid is a different failure: TriageSupportRequest stores
 * that one, with its tokens.
 */
class StoreFailedTriage
{
    use AsFake,
        AsObject;

    public function handle(SupportRequest $supportRequest, TriageFailureReason $reason, int $attempts): SupportRequestTriage
    {
        $triage = SupportRequestTriage::query()->create([
            'support_request_id' => $supportRequest->id,
            'status' => TriageStatus::Failed,
            'failure_reason' => $reason,
            'attempts' => $attempts,
            'model' => null,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'instructions_version' => (new SupportRequestTriageAgent)->instructionsVersion(),
        ]);

        Log::error('The triage failed. An admin must read the support request.', [
            'support_request_id' => $supportRequest->id,
            'triage_id' => $triage->id,
            'attempts' => $attempts,
            'reason' => $reason->value,
            'instructions_version' => $triage->instructions_version,
        ]);

        return $triage;
    }
}
