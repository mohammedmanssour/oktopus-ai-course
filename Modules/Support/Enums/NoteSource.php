<?php

namespace Modules\Support\Enums;

/**
 * Who gave the fact of a conversation note (ADR 0024). Code decides it from the stored messages of the turn
 * (CheckConversationNotes): a model proposes a source, and code can change it. Code never makes a note a note
 * from a tool: only a tool result of the turn can prove that.
 */
enum NoteSource: string
{
    /** A tool result of the turn has each value of the note: data of Oktopus. */
    case Tool = 'tool';

    /** The message of the user has each value: a statement that nobody checked. */
    case User = 'user';

    /** The answer of the assistant has each value: text of a model, not data of Oktopus. */
    case Assistant = 'assistant';
}
