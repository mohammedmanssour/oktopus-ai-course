<?php

namespace Modules\Support\Prompts;

use Carbon\CarbonInterface;
use Modules\Support\Http\Requests\StoreQuestionRequest;
use Modules\Support\Tools\LookupDrivenTrip;
use Modules\Support\Tools\LookupTrip;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;

/**
 * The prompt that asks SupportAgent for a direct answer to the question of a user.
 *
 * No admin reads a direct answer first, so the task says it: the model then writes no marker for an admin.
 *
 * The AI provider has no clock. "Last month" and "today" need the date of the question, so the prompt gives it,
 * in the time zone of the user: the time of the user, not the time of the server. The model gives the dates of a
 * period to ListTrips and LookupPayments.
 *
 * The prompt names the app of the question and the role of the user in it. A user who rides and drives is a rider
 * in the user app and a driver in the driver app, and the tool set of the run follows the same rule (ToolSet).
 *
 * When the user attached a trip, the prompt names its id, so the model knows which trip to read, with LookupTrip
 * or with LookupDrivenTrip. The action read the trip from the trips of the user in that app first: the id in the
 * prompt is always a trip of the user.
 */
class QuestionPrompt
{
    /**
     * @param  CarbonInterface  $askedAt  the moment of the question, in the time zone of the user
     * @param  Channel  $channel  the app of the question: the user app or the driver app
     */
    public static function for(string $question, CarbonInterface $askedAt, ?Trip $trip = null, Channel $channel = Channel::UserApp): string
    {
        return implode("\n", [
            'Task: write a direct answer to the question below. The user reads your answer in the app. No admin reads it first.',
            self::role('The user asks', $channel),
            self::moment('The user asks', $askedAt),
            '',
            $trip === null
                ? 'The user attached no trip.'
                : sprintf('The user asks about trip %d. Read it with the %s tool before you answer.', $trip->id, self::tripTool($channel)),
            '',
            UserText::block($question, StoreQuestionRequest::MAX_LENGTH),
        ]);
    }

    /**
     * "The user asks from the user app, as a rider." A user who rides and drives has the role of the channel.
     */
    public static function role(string $subject, Channel $channel): string
    {
        return match ($channel) {
            Channel::DriverApp => "{$subject} from the driver app, as a driver.",
            default => "{$subject} from the user app, as a rider.",
        };
    }

    /**
     * The tool that reads one trip in the tool set of the channel (ToolSet).
     */
    public static function tripTool(Channel $channel): string
    {
        return class_basename($channel === Channel::DriverApp ? LookupDrivenTrip::class : LookupTrip::class);
    }

    /**
     * "The user asks on Tuesday, 1 December 2026, at 10:00, in the time zone of the user: Asia/Dubai."
     */
    public static function moment(string $subject, CarbonInterface $moment): string
    {
        return sprintf('%s on %s, at %s, in the time zone of the user: %s.', $subject, $moment->format('l, j F Y'), $moment->format('H:i'), $moment->getTimezone()->getName());
    }
}
