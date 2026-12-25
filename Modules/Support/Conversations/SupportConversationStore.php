<?php

namespace Modules\Support\Conversations;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Storage\DatabaseConversationStore;

/**
 * The conversation store of Oktopus (ADR 0026): the store of the SDK, with one more read. The Support provider binds
 * it as the ConversationStore of the SDK, so the middleware of the SDK writes each turn through it, as before.
 *
 * The SDK reads the last 100 rows of a conversation (RemembersConversations::messages()). A count of rows is not a
 * count of tokens, and it does not know the conversation summary: the summary covers the turns 1 to
 * `through_turn`, and a history that starts at row 21 has a different turn 1. So Oktopus reads the history itself,
 * from the user row of the first turn that the summary does not cover. Each row is built again with the methods of
 * the SDK, so a read history is the same as the history of the SDK.
 *
 * A turn is one user row and one assistant row. The SDK writes the two after the run, also for a run that failed
 * after its first step. A run that failed before its first step writes no row. The ids are UUIDv7, so the sequence
 * of the ids is the sequence of the turns. StoredRowFormTest holds the form of the rows that this class reads: run it
 * after each upgrade of the SDK.
 *
 * transcriptPage() reads the rows for the client, the newest first, a page at a time (Transcript, ADR 0028). The
 * history and the transcript come from the same rows.
 */
class SupportConversationStore extends DatabaseConversationStore
{
    /**
     * The messages of the conversation from the given turn to the newest turn, the oldest first. One query.
     *
     * @param  int  $firstTurn  the number of the first turn to read, from 1
     * @return list<Message>
     */
    public function historyFrom(string $conversationId, int $firstTurn): array
    {
        $rows = $this->table($this->messagesTable())
            ->where('conversation_id', $conversationId)
            ->when($firstTurn > 1, fn ($query) => $query->where('id', '>=', $this->table($this->messagesTable())
                ->select('id')
                ->where('conversation_id', $conversationId)
                ->where('role', 'user')
                ->orderBy('id')
                ->offset($firstTurn - 1)
                ->limit(1)))
            ->orderBy('id')
            ->get();

        $messages = [];

        foreach ($rows as $row) {
            array_push($messages, ...($row->role === 'user' ? [$this->userMessageFrom($row)] : $this->assistantTurnFrom($row)));
        }

        return $messages;
    }

    /**
     * The stored prompt of one question, by the id of its row. Null when the row is not there.
     */
    public function promptOf(string $messageId): ?string
    {
        $content = $this->table($this->messagesTable())->where('id', $messageId)->where('role', 'user')->value('content');

        return $content === null ? null : (string) $content;
    }

    /**
     * One page of the rows of the conversation, the newest first, with a cursor for the older rows. A turn is two
     * rows, so a page of an even number of rows never cuts a turn.
     *
     * @return CursorPaginator<int, object{id: string, role: string, content: string, steps: string, status: string, created_at: string}>
     */
    public function transcriptPage(string $conversationId, int $rows, ?string $cursor = null): CursorPaginator
    {
        return $this->table($this->messagesTable())
            ->where('conversation_id', $conversationId)
            ->orderByDesc('id')
            ->cursorPaginate($rows, ['*'], 'cursor', $cursor);
    }
}
