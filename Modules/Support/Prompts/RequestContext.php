<?php

namespace Modules\Support\Prompts;

use Carbon\CarbonInterface;
use LogicException;
use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;

/**
 * The facts of one request, as a block of data in a prompt: the moment, the app, and the role of the user, between
 * the tags `<request_context>` and `</request_context>` (ADR 0021).
 *
 * The instructions of SupportAgent are the same for each request of a channel and a task, so a fact that changes
 * with each request is here and not in them. The date changes each day: in the instructions, it would change their
 * version each day and end the cache of Module 8.
 *
 * Each fact comes from the code: the moment from the action, the app from the credential or the support request.
 * Nothing in the block comes from the text of a user, so the block needs no cut and no removal of tags. The role is
 * the role of the app: a user who rides and drives is a rider in the user app and a driver in the driver app, as
 * the tool set of the run (ToolSet).
 */
final class RequestContext
{
    public const string OpeningTag = '<request_context>';

    public const string ClosingTag = '</request_context>';

    /**
     * The block of a question in a chat or on the questions route.
     *
     * @param  CarbonInterface  $askedAt  the moment of the question, in the time zone of the user
     */
    public static function question(CarbonInterface $askedAt, Channel $channel): string
    {
        return self::block([
            'Asked on: '.self::moment($askedAt).', in the time zone of the user: '.$askedAt->getTimezone()->getName().'.',
            'App: '.self::app($channel).'.',
            'Role of the user: '.self::role($channel).'.',
        ]);
    }

    /**
     * The block of a support request that a draft answers. The moment is the moment when the writer sent it, in the
     * time zone of the writer: "today" in the text of the writer is that day, not the day of the draft.
     */
    public static function supportRequest(SupportRequest $supportRequest): string
    {
        $sentAt = ($supportRequest->created_at ?? now())->copy()->setTimezone($supportRequest->user->getTimezone());

        return self::block([
            "Support request: {$supportRequest->id}.",
            'Sent on: '.self::moment($sentAt).', in the time zone of the writer: '.$sentAt->getTimezone()->getName().'.',
            'App: '.self::app($supportRequest->channel).'.',
            'Role of the writer: '.self::role($supportRequest->channel).'.',
        ]);
    }

    /**
     * "Tuesday, 1 December 2026, at 10:00"
     */
    public static function moment(CarbonInterface $moment): string
    {
        return $moment->format('l, j F Y').', at '.$moment->format('H:i');
    }

    /**
     * @param  list<string>  $lines
     */
    private static function block(array $lines): string
    {
        return implode("\n", [self::OpeningTag, ...$lines, self::ClosingTag]);
    }

    private static function app(Channel $channel): string
    {
        return match ($channel) {
            Channel::UserApp => 'the user app',
            Channel::DriverApp => 'the driver app',
            Channel::AdminPanel => throw new LogicException('The admin panel has no chat, and a support request does not come from it.'),
        };
    }

    private static function role(Channel $channel): string
    {
        return $channel === Channel::DriverApp ? 'driver' : 'rider';
    }
}
