<?php

namespace Modules\Support\Transformers;

use League\Fractal\TransformerAbstract;
use Modules\Support\Models\SupportRequest;

/**
 * A support request, for the rider or the driver who sent it: what Oktopus stored. It never has the triage:
 * the triage is for an admin, and the writer must not read a priority or a summary of the model.
 */
class SentSupportRequestTransformer extends TransformerAbstract
{
    /**
     * @return array{id: int, trip_id: ?int, body: string, created_at: ?string}
     */
    public function transform(SupportRequest $supportRequest): array
    {
        return [
            'id' => $supportRequest->id,
            'trip_id' => $supportRequest->trip_id,
            'body' => $supportRequest->body,
            'created_at' => $supportRequest->created_at?->toIso8601String(),
        ];
    }
}
