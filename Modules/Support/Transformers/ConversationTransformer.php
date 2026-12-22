<?php

namespace Modules\Support\Transformers;

use League\Fractal\TransformerAbstract;
use Modules\Support\Models\StoredConversation;

/**
 * A stored conversation in the list of the user: the title, and the time of the last turn. The list sorts by it.
 */
class ConversationTransformer extends TransformerAbstract
{
    /**
     * @return array{id: string, title: string, last_turn_at: ?string, created_at: ?string}
     */
    public function transform(StoredConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'last_turn_at' => $conversation->updated_at?->toIso8601String(),
            'created_at' => $conversation->created_at?->toIso8601String(),
        ];
    }
}
