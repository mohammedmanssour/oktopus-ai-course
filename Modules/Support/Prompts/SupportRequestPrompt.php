<?php

namespace Modules\Support\Prompts;

use Modules\Support\Models\SupportRequest;

/**
 * The prompt that asks SupportAgent for a draft answer to one support request.
 *
 * It has four parts: the task, the facts of the request as a block of data (`<request_context>`, RequestContext),
 * the attached trip, and the text of the writer as a block of data.
 * The agent has the tool set of the channel of the support request (ADR 0020), so the prompt names the id of the
 * attached trip and the tool that reads it: LookupTrip for a rider, LookupDrivenTrip for a driver. The prompt names
 * the id of the support request in the block: ListSupportRequests lists it with the earlier support requests of the
 * writer. The block gives the moment when the writer sent the support request, in the time zone of the writer.
 */
class SupportRequestPrompt
{
    public static function for(SupportRequest $supportRequest): string
    {
        $trip = $supportRequest->trip_id === null
            ? 'The writer attached no trip to it.'
            : sprintf('The writer attached trip %d to it. Read it with the %s tool before you write the draft.', $supportRequest->trip_id, QuestionPrompt::tripTool($supportRequest->channel));

        return implode("\n", [
            'Task: write a draft answer to the support request below. An admin reads the draft, corrects it and sends it to the writer.',
            '',
            RequestContext::supportRequest($supportRequest),
            '',
            $trip,
            '',
            UserText::block($supportRequest->body, SupportRequest::MaxBodyLength),
        ]);
    }
}
