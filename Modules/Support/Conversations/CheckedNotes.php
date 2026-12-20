<?php

namespace Modules\Support\Conversations;

/**
 * The notes of one summary after CheckConversationNotes: the notes that Oktopus stores, and the counts of the notes
 * that code changed. The counts go into the log and into the result of a conversation script, without text.
 */
final readonly class CheckedNotes
{
    /**
     * @param  list<ConversationNote>  $notes  the notes to store, each with the source that its turn proves
     * @param  int  $changed  the notes that got a different source than the model proposed
     * @param  array<string, int>  $dropped  the notes that were dropped, by reason (CheckConversationNotes)
     */
    public function __construct(
        public array $notes,
        public int $changed,
        public array $dropped,
    ) {}

    public function droppedCount(): int
    {
        return array_sum($this->dropped);
    }
}
