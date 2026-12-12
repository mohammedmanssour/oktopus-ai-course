<?php

namespace Modules\Support\Transformers;

use League\Fractal\TransformerAbstract;
use Modules\Support\Models\SupportRequestDraft;

/**
 * A draft answer, for an admin: the text, and what wrote it.
 */
class SupportRequestDraftTransformer extends TransformerAbstract
{
    /**
     * @return array{id: int, support_request_id: int, text: string, is_complete: bool, model: string, usage: array{input_tokens: int, output_tokens: int}, instructions_version: string, created_at: ?string}
     */
    public function transform(SupportRequestDraft $draft): array
    {
        return [
            'id' => $draft->id,
            'support_request_id' => $draft->support_request_id,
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
