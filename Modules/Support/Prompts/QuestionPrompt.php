<?php

namespace Modules\Support\Prompts;

use Modules\Support\Http\Requests\StoreQuestionRequest;

/**
 * The prompt that asks SupportAgent for a direct answer to the question of a user.
 *
 * No admin reads a direct answer first, so the task says it: the model then writes no marker for an admin.
 */
class QuestionPrompt
{
    public static function for(string $question): string
    {
        return implode("\n", [
            'Task: write a direct answer to the question below. The user reads your answer in the app. No admin reads it first.',
            '',
            UserText::block($question, StoreQuestionRequest::MAX_LENGTH),
        ]);
    }
}
