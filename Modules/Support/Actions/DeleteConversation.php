<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Conversations\ConversationLock;
use Modules\Support\Exceptions\ConversationBusyException;
use Modules\Support\Models\StoredConversation;

/**
 * Deletes a stored conversation with its record (ADR 0027): the messages of each turn, the conversation summaries
 * with their notes, and the row of the conversation. The three deletes run in one transaction, so a failure keeps
 * each row.
 *
 * The rows of the context inspector stay. They hold sizes and names, no text, and the scheduler prunes them after
 * inspector.keep_days (ADR 0018).
 *
 * The action takes the lock of the conversation: a run in progress writes its turn after the last event, and a
 * delete before that leaves the messages of the turn with no conversation. So a conversation with a run in progress
 * throws ConversationBusyException.
 *
 * The caller found the conversation: the owner through LoadConversation::find(), or the prune command by its age.
 */
class DeleteConversation
{
    use AsFake,
        AsObject;

    /**
     * @throws ConversationBusyException when a run of the conversation is in progress
     */
    public function handle(StoredConversation $stored): void
    {
        $lock = ConversationLock::take($stored->id);

        try {
            DB::transaction(function () use ($stored): void {
                $stored->messages()->delete();
                $stored->summaries()->delete();
                $stored->delete();
            });
        } finally {
            $lock->release();
        }
    }
}
