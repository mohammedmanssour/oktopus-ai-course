<?php

namespace Modules\Support\Transformers;

use League\Fractal\TransformerAbstract;
use Modules\Support\Models\SupportRequestTriage;

/**
 * A triage, for an admin: what the model wrote about a support request after the checks of the app, and
 * what wrote it.
 *
 * The summary is text of a model about text of an unknown person. A client shows it as plain text.
 */
class SupportRequestTriageTransformer extends TransformerAbstract
{
    /**
     * @return array{id: int, support_request_id: int, category: string, priority: string, language: string, summary: string, is_safety_report: bool, amounts: list<array{value: int, currency: ?string, label: string}>, model: string, usage: array{input_tokens: int, output_tokens: int}, instructions_version: string, created_at: ?string}
     */
    public function transform(SupportRequestTriage $triage): array
    {
        return [
            'id' => $triage->id,
            'support_request_id' => $triage->support_request_id,
            'category' => $triage->category->value,
            'priority' => $triage->priority->value,
            'language' => $triage->language,
            'summary' => $triage->summary,
            'is_safety_report' => $triage->is_safety_report,
            'amounts' => $triage->amounts,
            'model' => $triage->model,
            'usage' => [
                'input_tokens' => $triage->input_tokens,
                'output_tokens' => $triage->output_tokens,
            ],
            'instructions_version' => $triage->instructions_version,
            'created_at' => $triage->created_at?->toIso8601String(),
        ];
    }
}
