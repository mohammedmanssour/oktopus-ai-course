<?php

namespace Modules\Support\Prompts;

use Carbon\CarbonInterface;
use Modules\Support\Http\Requests\StoreQuestionRequest;
use Modules\Trips\Models\Trip;

/**
 * The prompt that asks SupportAgent for a direct answer to the question of a user.
 *
 * No admin reads a direct answer first, so the task says it: the model then writes no marker for an admin.
 *
 * The AI provider has no clock. "Last month" and "today" need the date of the question, so the prompt gives it,
 * in the time zone of the user: the time of the user, not the time of the server. The model gives the dates of a
 * period to ListTrips and LookupPayments.
 *
 * When the user attached a trip, the prompt names its id, so the model knows which trip to read with
 * LookupTrip. The action read the trip from the trips of the user first: the id in the prompt is always a
 * trip of the user.
 */
class QuestionPrompt
{
    /**
     * @param  CarbonInterface  $askedAt  the moment of the question, in the time zone of the user
     */
    public static function for(string $question, CarbonInterface $askedAt, ?Trip $trip = null): string
    {
        return implode("\n", [
            'Task: write a direct answer to the question below. The user reads your answer in the app. No admin reads it first.',
            self::moment('The user asks', $askedAt),
            '',
            $trip === null
                ? 'The user attached no trip.'
                : "The user asks about trip {$trip->id}. Read it with the LookupTrip tool before you answer.",
            '',
            UserText::block($question, StoreQuestionRequest::MAX_LENGTH),
        ]);
    }

    /**
     * "The user asks on Tuesday, 1 December 2026, at 10:00, in the time zone of the user: Asia/Dubai."
     */
    public static function moment(string $subject, CarbonInterface $moment): string
    {
        return sprintf('%s on %s, at %s, in the time zone of the user: %s.', $subject, $moment->format('l, j F Y'), $moment->format('H:i'), $moment->getTimezone()->getName());
    }
}
