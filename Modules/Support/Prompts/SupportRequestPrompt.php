<?php

namespace Modules\Support\Prompts;

use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;

/**
 * The prompt that asks SupportAgent for a draft answer to one support request.
 *
 * It has three parts: the task, what the app knows about the writer, and the text of the writer as a block of data.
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
            : 'The writer attached one trip to it. You cannot see that trip.';

        return implode("\n", [
            'Task: write a draft answer to the support request below. An admin reads the draft, corrects it and sends it to the writer.',
            '',
            $writer,
            $trip,
            '',
            UserText::block($supportRequest->body, SupportRequest::MaxBodyLength),
        ]);
    }
}
