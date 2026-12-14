<?php

namespace Modules\Support\Transformers;

use League\Fractal\Resource\Item;
use League\Fractal\Resource\NullResource;
use League\Fractal\TransformerAbstract;
use Modules\Support\Models\SupportRequest;

/**
 * A support request, for an admin: the text of the writer, and the current triage.
 */
class SupportRequestTransformer extends TransformerAbstract
{
    /**
     * @var list<string>
     */
    protected array $defaultIncludes = ['triage'];

    /**
     * @return array{id: int, user_id: int, channel: string, trip_id: ?int, body: string, created_at: ?string}
     */
    public function transform(SupportRequest $supportRequest): array
    {
        return [
            'id' => $supportRequest->id,
            'user_id' => $supportRequest->user_id,
            'channel' => $supportRequest->channel->value,
            'trip_id' => $supportRequest->trip_id,
            'body' => $supportRequest->body,
            'created_at' => $supportRequest->created_at?->toIso8601String(),
        ];
    }

    /**
     * The current triage. Empty when the support request has no triage yet: it then has no priority, and the
     * client must not show it as a support request of a low priority.
     */
    public function includeTriage(SupportRequest $supportRequest): Item|NullResource
    {
        if (! $supportRequest->latestTriage) {
            return $this->null();
        }

        return $this->item($supportRequest->latestTriage, new SupportRequestTriageTransformer);
    }
}
