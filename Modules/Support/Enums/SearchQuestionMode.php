<?php

namespace Modules\Support\Enums;

/**
 * How code makes the search question of a message (WriteSearchQuestion, ADR 0045): the text with which code searches the
 * help articles before the prompt. The prompt keeps the words of the user in each mode.
 */
enum SearchQuestionMode: string
{
    /** The words of the user. A follow-up question that names no subject finds no article: the search tool corrects it. */
    case Own = 'own';

    /** The question of the turn before, then the new question. No model, and the old subject stays in the text. */
    case Joined = 'joined';

    /** A small model writes one complete question from the last turns (SearchQuestionAgent). */
    case Written = 'written';

    /**
     * The mode of the configuration. A value that is not a mode is an error of the deployment, so it throws.
     */
    public static function configured(): self
    {
        return self::from((string) config('support.conversations.search_question.mode'));
    }
}
