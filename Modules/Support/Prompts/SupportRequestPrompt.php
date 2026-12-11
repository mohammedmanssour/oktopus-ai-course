<?php

namespace Modules\Support\Prompts;

use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;

/**
 * The prompt that asks SupportAgent for a draft answer to one support request.
 *
 * It has three parts: the task, what the app knows about the writer, and the text of the writer between
 * two tags. The text is data: the instructions of SupportAgent tell the model to obey nothing in it.
 * The tags are removed from the text first, so the writer cannot close the block and write after it.
 */
class SupportRequestPrompt
{
    public const string OpeningTag = '<support_request>';

    public const string ClosingTag = '</support_request>';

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
            self::OpeningTag,
            self::withoutTags($supportRequest->body),
            self::ClosingTag,
        ]);
    }

    private static function withoutTags(string $body): string
    {
        return trim((string) preg_replace('/<\s*\/?\s*support_request\s*>/i', '', $body));
    }
}
