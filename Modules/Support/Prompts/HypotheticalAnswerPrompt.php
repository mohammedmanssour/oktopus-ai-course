<?php

namespace Modules\Support\Prompts;

use Modules\Support\Http\Requests\StoreQuestionRequest;
use Modules\Users\Enums\Channel;

/**
 * The prompt of HypotheticalAnswerAgent (ADR 0054): the app, and the text of the message between the tags of the text of a
 * user. It has no conversation and no data of the user. UserText removes each tag of a delimiter from the text.
 */
final class HypotheticalAnswerPrompt
{
    public static function for(string $message, Channel $channel): string
    {
        return sprintf("App: %s\n\nTask: write the text of a help article that answers this message.\n\n%s", $channel->value, UserText::block($message, StoreQuestionRequest::MAX_LENGTH));
    }
}
