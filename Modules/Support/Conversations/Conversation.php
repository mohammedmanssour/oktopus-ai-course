<?php

namespace Modules\Support\Conversations;

use Laravel\Ai\Messages\Message;

/**
 * One conversation of a user with SupportAgent, as a run reads it: its id, the history, the number of the turn that
 * runs next, and the number of the first turn in the history.
 *
 * The history is the messages of the earlier turns, as the AI provider gets them again: the prompt of each turn,
 * each assistant message with its tool calls, and each tool result. The AI provider keeps no state between two
 * turns, so each step of a turn sends the whole history.
 *
 * The object comes from the server, never from a client: a client can change each earlier message that it sends.
 * StartConversation makes it for a new conversation, and LoadConversation reads it from the store (ADR 0026). The
 * history starts at the first turn that the newest conversation summary does not cover: the summary replaces the
 * turns before it. Without a summary, the first turn is 1.
 */
final readonly class Conversation
{
    /**
     * @param  string  $id  the id of the stored conversation: the rows of the context inspector have it
     * @param  list<Message>  $history  the messages of the earlier turns from $firstTurn, the oldest first
     * @param  int  $turn  the number of the turn that runs next, from 1
     * @param  int  $firstTurn  the number of the first turn in the history, from 1
     */
    public function __construct(
        public string $id,
        public array $history = [],
        public int $turn = 1,
        public int $firstTurn = 1,
    ) {}

    /**
     * The number of the last turn in the history: 0 for a conversation with no turn yet.
     */
    public function lastTurn(): int
    {
        return $this->turn - 1;
    }
}
