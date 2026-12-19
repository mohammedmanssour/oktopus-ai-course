<?php

namespace Modules\Support\Prompts;

use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;

/**
 * The prompt that asks SupportAgent for a draft answer to one support request.
 *
 * It has three parts: the task, what the app knows about the writer, and the text of the writer as a block of data.
 * For a support request from the user app, the agent has the tools of the writer, so the prompt names the id of
 * the attached trip and tells the model to read it. For a support request from the driver app, the agent has no
 * tools until the driver app has its own tool set, so the prompt says that the model cannot see the trip.
 *
 * The prompt gives the moment when the writer sent the support request, in the time zone of the writer. "Today"
 * in the text of the writer is the day of that moment, not the day when an admin asks for the draft.
 */
class SupportRequestPrompt
{
    public static function for(SupportRequest $supportRequest): string
    {
        $writer = $supportRequest->channel === Channel::DriverApp
            ? 'The writer sent it from the driver app, as a driver.'
            : 'The writer sent it from the user app, as a rider.';

        $trip = match (true) {
            $supportRequest->trip_id === null => 'The writer attached no trip to it.',
            $supportRequest->channel === Channel::DriverApp => 'The writer attached one trip to it. You cannot see that trip.',
            default => "The writer attached trip {$supportRequest->trip_id} to it. Read it with the LookupTrip tool before you write the draft.",
        };

        return implode("\n", [
            'Task: write a draft answer to the support request below. An admin reads the draft, corrects it and sends it to the writer.',
            '',
            $writer,
            QuestionPrompt::moment('The writer sent it', ($supportRequest->created_at ?? now())->copy()->setTimezone($supportRequest->user->getTimezone())),
            $trip,
            '',
            UserText::block($supportRequest->body, SupportRequest::MaxBodyLength),
        ]);
    }
}
