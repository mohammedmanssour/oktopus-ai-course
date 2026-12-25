<?php

namespace Modules\Support\Enums;

/**
 * Where the search question of one message came from (SearchQuestionData, ADR 0045). The log line of the answer has it,
 * so the team counts the messages that used the small model, and the messages for which it failed.
 */
enum SearchQuestionOrigin: string
{
    /** The words of the user: the mode is `own`, or the message needs no other text. */
    case Own = 'own';

    /** The question of the turn before, joined with the words of the user. */
    case Joined = 'joined';

    /** The small model wrote the question. */
    case Written = 'written';

    /** The small model failed, or its result was not valid. The text is the words of the user. */
    case Failed = 'failed';
}
