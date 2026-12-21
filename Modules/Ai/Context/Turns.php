<?php

namespace Modules\Ai\Context;

use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\ToolResultMessage;

/**
 * Divides the messages of a conversation into turns. A turn starts at a message of the user that is not a tool
 * result and not a summary, and it has each message after it up to the next turn: the assistant messages with their
 * tool calls, and the tool results.
 *
 * CompactConversation and the conversation summary use it, so neither one cuts inside a turn: the AI provider
 * refuses a tool call without its result.
 */
final class Turns
{
    /**
     * The turns of the messages, the oldest first. A message before the first message of the user goes into the
     * first turn.
     *
     * @param  array<int, Message>  $messages
     * @return list<non-empty-list<Message>>
     */
    public static function of(array $messages): array
    {
        $turns = [];
        $started = false;

        foreach (array_values($messages) as $message) {
            if ($turns === [] || ($started && self::starts($message))) {
                $turns[] = [];
            }

            $started = $started || self::starts($message);
            $turns[count($turns) - 1][] = $message;
        }

        return $turns;
    }

    /**
     * True when the message starts a turn: a message of the user. A tool result has the role of the user in some
     * APIs, and it is not a message of the user. A summary replaces turns, and it is not a turn. An instruction of
     * one step (StepInstruction) is text of Oktopus, not of the user.
     */
    public static function starts(Message $message): bool
    {
        return ! $message instanceof ToolResultMessage
            && ! $message instanceof SummaryMessage
            && ! $message instanceof StepInstruction
            && $message->role === MessageRole::User;
    }
}
