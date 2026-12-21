<?php

namespace Modules\Support\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\Turns;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Conversations\SupportConversationStore;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;

/**
 * Reads a stored conversation for its next turn (ADR 0026): the newest conversation summary, and the history from
 * the first turn that the summary does not cover. The summary replaces the turns before it, so they are not read.
 *
 * The caller reads the history one time for each turn, before the stream, and gives the same Conversation to the
 * check of the context limit and to the agent. So the check and the first step measure the same messages.
 *
 * The action reads the conversation that the caller gives. It does not check who owns it.
 */
class LoadConversation
{
    use AsFake,
        AsObject;

    public function __construct(private readonly SupportConversationStore $store) {}

    public function handle(StoredConversation $stored): Conversation
    {
        $firstTurn = (ConversationSummary::latestFor($stored->id)->through_turn ?? 0) + 1;
        $history = $this->store->historyFrom($stored->id, $firstTurn);

        return new Conversation($stored->id, $history, $firstTurn + count(Turns::of($history)), $firstTurn);
    }
}
