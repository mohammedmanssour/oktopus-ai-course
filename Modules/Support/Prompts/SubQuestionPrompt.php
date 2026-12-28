<?php

namespace Modules\Support\Prompts;

use Modules\Support\Http\Requests\StoreQuestionRequest;

/**
 * The prompt of SubQuestionAgent (ADR 0053): the text of the message between the tags of the text of a user. It has no
 * conversation and no data of the user. UserText removes each tag of a delimiter from the text.
 */
final class SubQuestionPrompt
{
    public static function for(string $message): string
    {
        return "Task: write the questions of this message.\n\n".UserText::block($message, StoreQuestionRequest::MAX_LENGTH);
    }
}
