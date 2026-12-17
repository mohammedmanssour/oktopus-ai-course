<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AnswerData;
use Modules\Support\Enums\DraftStatus;
use Modules\Support\Models\SupportRequestDraft;

/**
 * Completes a pending draft with the answer of its run: the text, and what wrote it. The worker of the AI queue
 * calls it when the run ends (QueueSupportRequestDraft).
 *
 * A draft answer that stopped at a limit is stored with is_complete false: the AI provider billed it, and the
 * admin must see that it is partial. Only a pending draft changes, in one statement: a draft that is failed
 * already stays failed, and the answer goes to the log only.
 */
class CompleteSupportRequestDraft
{
    use AsFake,
        AsObject;

    public function handle(SupportRequestDraft $draft, AnswerData $answer): SupportRequestDraft
    {
        $completed = SupportRequestDraft::query()
            ->whereKey($draft->id)
            ->where('status', DraftStatus::Pending)
            ->update([
                'status' => DraftStatus::Completed,
                'text' => $answer->text,
                'is_complete' => $answer->meta->is_complete,
                'model' => $answer->meta->model,
                'input_tokens' => $answer->meta->input_tokens,
                'output_tokens' => $answer->meta->output_tokens,
            ]);

        $draft->refresh();

        Log::info($completed === 1 ? 'The model wrote a draft answer.' : 'The model wrote a draft answer for a draft that is not pending.', [
            'draft_id' => $draft->id,
            'admin_id' => $draft->admin_id,
            'support_request_id' => $draft->support_request_id,
            'instructions_version' => $draft->instructions_version,
            ...$answer->meta->toArray(),
        ]);

        return $draft;
    }
}
