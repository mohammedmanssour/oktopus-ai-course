<?php

namespace Modules\Support\Transformers;

use League\Fractal\TransformerAbstract;
use Modules\Support\Models\SupportRequestDraft;

/**
 * A draft answer, for an admin: its status, the text, and what wrote it.
 *
 * A pending draft has no text, no model, and no usage yet. `invocation_id` is the id of its run: in each broadcast
 * event on the private channel of the admin, and in the rows of the context inspector. A failed draft has the
 * reason, and never the error.
 */
class SupportRequestDraftTransformer extends TransformerAbstract
{
    /**
     * @return array{id: int, support_request_id: int, status: string, failure_reason: ?string, invocation_id: ?string, text: ?string, is_complete: ?bool, model: ?string, usage: array{input_tokens: ?int, output_tokens: ?int}, instructions_version: string, created_at: ?string}
     */
    public function transform(SupportRequestDraft $draft): array
    {
        return [
            'id' => $draft->id,
            'support_request_id' => $draft->support_request_id,
            'status' => $draft->status->value,
            'failure_reason' => $draft->failure_reason?->value,
            'invocation_id' => $draft->invocation_id,
            'text' => $draft->text,
            'is_complete' => $draft->is_complete,
            'model' => $draft->model,
            'usage' => [
                'input_tokens' => $draft->input_tokens,
                'output_tokens' => $draft->output_tokens,
            ],
            'instructions_version' => $draft->instructions_version,
            'created_at' => $draft->created_at?->toIso8601String(),
        ];
    }
}
