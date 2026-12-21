<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * What a user sends with one question: the text, the trip the question is about, when the user attached one, and
 * the stored conversation that the question continues.
 */
class QuestionData
{
    use AsDTO;

    public string $question;

    /** The id of a trip of the user, from the screen of the trip in the app. Null when the user attached no trip. */
    public ?int $trip_id = null;

    /** The id of a stored conversation, from the `start` part of an earlier answer. Null for a new conversation. */
    public ?string $conversation_id = null;
}
