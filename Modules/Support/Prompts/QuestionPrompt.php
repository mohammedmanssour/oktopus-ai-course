<?php

namespace Modules\Support\Prompts;

use Modules\Support\Http\Requests\StoreQuestionRequest;
use Modules\Trips\Models\Trip;

/**
 * The prompt that asks SupportAgent for a direct answer to the question of a user.
 *
 * No admin reads a direct answer first, so the task says it: the model then writes no marker for an admin.
 * When the user attached a trip, the prompt names its id, so the model knows which trip to read with
 * LookupTrip. The action read the trip from the trips of the user first: the id in the prompt is always a
 * trip of the user.
 */
class QuestionPrompt
{
    public static function for(string $question, ?Trip $trip = null): string
    {
        return implode("\n", [
            'Task: write a direct answer to the question below. The user reads your answer in the app. No admin reads it first.',
            '',
            $trip === null
                ? 'The user attached no trip.'
                : "The user asks about trip {$trip->id}. Read it with the LookupTrip tool before you answer.",
            '',
            UserText::block($question, StoreQuestionRequest::MAX_LENGTH),
        ]);
    }
}
