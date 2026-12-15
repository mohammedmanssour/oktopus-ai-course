<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * What a user sends with one question: the text, and the trip the question is about, when the user attached one.
 */
class QuestionData
{
    use AsDTO;

    public string $question;

    /** The id of a trip of the user, from the screen of the trip in the app. Null when the user attached no trip. */
    public ?int $trip_id = null;
}
