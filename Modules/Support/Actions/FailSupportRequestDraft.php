<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Enums\DraftFailureReason;
use Modules\Support\Enums\DraftStatus;
use Modules\Support\Models\SupportRequestDraft;

/**
 * Marks a pending draft as failed, with the reason. The worker of the AI queue calls it when the job of the run
 * fails (QueueSupportRequestDraft). Without it, a run that fails leaves a draft that is pending for all time,
 * and the admin waits for a text that never comes.
 *
 * The draft gets the reason and not the error: the error is in the log of the worker and in the failed jobs of
 * Horizon. Only a pending draft changes: a completed draft stays completed.
 */
class FailSupportRequestDraft
{
    use AsFake,
        AsObject;

    public function handle(SupportRequestDraft $draft, DraftFailureReason $reason): SupportRequestDraft
    {
        SupportRequestDraft::query()
            ->whereKey($draft->id)
            ->where('status', DraftStatus::Pending)
            ->update(['status' => DraftStatus::Failed, 'failure_reason' => $reason]);

        $draft->refresh();

        Log::warning('A draft answer failed.', [
            'draft_id' => $draft->id,
            'admin_id' => $draft->admin_id,
            'support_request_id' => $draft->support_request_id,
            'reason' => $reason->value,
        ]);

        return $draft;
    }
}
