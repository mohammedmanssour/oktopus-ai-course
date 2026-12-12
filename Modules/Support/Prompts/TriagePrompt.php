<?php

namespace Modules\Support\Prompts;

use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;

/**
 * The prompt that asks SupportRequestTriageAgent for the triage of one support request.
 *
 * It has three parts: the task, the app of the writer, and the text of the writer as a block of data.
 */
class TriagePrompt
{
    public static function for(SupportRequest $supportRequest): string
    {
        $writer = $supportRequest->channel === Channel::DriverApp
            ? 'The writer sent it from the driver app, as a driver.'
            : 'The writer sent it from the user app, as a rider.';

        return implode("\n", [
            'Task: write the triage of the support request below.',
            '',
            $writer,
            '',
            UserText::block($supportRequest->body, SupportRequest::MaxBodyLength),
        ]);
    }
}
