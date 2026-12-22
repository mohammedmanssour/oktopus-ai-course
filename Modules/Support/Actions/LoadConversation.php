<?php

namespace Modules\Support\Actions;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\Turns;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Conversations\SupportConversationStore;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * The one way to a stored conversation (ADR 0026, ADR 0027). It has two steps, because the lock of a conversation
 * comes between them (ConversationLock):
 *
 * 1. find() reads the row of the conversation for the user and the app of the credential. A conversation of a
 *    different user, of the other app, a deleted conversation, and an unknown id each throw
 *    ModelNotFoundException: the same 404. An id names a record. It does not prove a right to it.
 * 2. handle() reads the newest conversation summary, and the history from the first turn that the summary does not
 *    cover. The summary replaces the turns before it, so they are not read.
 *
 * A job has no request and no user: findForBackground() reads a conversation by its id only. The name says so, and
 * an architecture test lists the classes that can call it (StoredConversationsHaveOneEntryTest).
 *
 * The caller reads the history one time for each turn, before the stream, and gives the same Conversation to the
 * check of the context limit and to the agent. So the check and the first step measure the same messages.
 *
 * The client reads the conversations of the user through the same scope (ADR 0028): latestFor() gives the list, and
 * transcriptPage() gives the stored rows of a conversation that find() returned, a page at a time.
 */
class LoadConversation
{
    use AsFake,
        AsObject;

    public function __construct(private readonly SupportConversationStore $store) {}

    /**
     * The conversation of this user in this app.
     *
     * @throws ModelNotFoundException<StoredConversation> when the user has no such conversation in the app
     */
    public function find(User $user, Channel $channel, string $id): StoredConversation
    {
        return StoredConversation::query()->ownedBy($user, $channel)->findOrFail($id);
    }

    /**
     * The conversation with this id, for a job that has no user. Null when it was deleted.
     */
    public function findForBackground(string $id): ?StoredConversation
    {
        return StoredConversation::query()->find($id);
    }

    /**
     * The conversations of this user in this app that have one turn or more, the one with the newest turn first.
     *
     * @return CursorPaginator<int, StoredConversation>
     */
    public function latestFor(User $user, Channel $channel, int $perPage = 20, ?string $cursor = null): CursorPaginator
    {
        return StoredConversation::query()
            ->ownedBy($user, $channel)
            ->whereHas('messages')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage, ['*'], 'cursor', $cursor);
    }

    /**
     * One page of the stored rows of the conversation, the newest first.
     *
     * @return CursorPaginator<int, object{id: string, role: string, content: string, steps: string, status: string, created_at: string}>
     */
    public function transcriptPage(StoredConversation $stored, int $rows, ?string $cursor = null): CursorPaginator
    {
        return $this->store->transcriptPage($stored->id, $rows, $cursor);
    }

    public function handle(StoredConversation $stored): Conversation
    {
        $firstTurn = (ConversationSummary::latestFor($stored->id)->through_turn ?? 0) + 1;
        $history = $this->store->historyFrom($stored->id, $firstTurn);

        return new Conversation($stored->id, $history, $firstTurn + count(Turns::of($history)), $firstTurn);
    }
}
