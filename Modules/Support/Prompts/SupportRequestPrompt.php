<?php

namespace Modules\Support\Prompts;

use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;

/**
 * The prompt that asks SupportAgent for a draft answer to one support request.
 *
 * It has three parts: the task, what the app knows about the writer, and the text of the writer as a block of data.
 * The agent has the tool set of the channel of the support request (ADR 0020), so the prompt names the id of the
 * attached trip and the tool that reads it: LookupTrip for a rider, LookupDrivenTrip for a driver. The prompt names
 * the id of the support request: ListSupportRequests lists it with the earlier support requests of the writer.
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

        $trip = $supportRequest->trip_id === null
            ? 'The writer attached no trip to it.'
            : sprintf('The writer attached trip %d to it. Read it with the %s tool before you write the draft.', $supportRequest->trip_id, QuestionPrompt::tripTool($supportRequest->channel));

        return implode("\n", [
            'Task: write a draft answer to the support request below. An admin reads the draft, corrects it and sends it to the writer.',
            '',
            "This is support request {$supportRequest->id}.",
            $writer,
            QuestionPrompt::moment('The writer sent it', ($supportRequest->created_at ?? now())->copy()->setTimezone($supportRequest->user->getTimezone())),
            $trip,
            '',
            UserText::block($supportRequest->body, SupportRequest::MaxBodyLength),
        ]);
    }
}
