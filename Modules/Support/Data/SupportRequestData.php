<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * What a rider or a driver sends with one support request: the text, and the trip it is about, when the
 * writer attached one. The writer and the app are not here: they come from the credential, never from the body.
 */
class SupportRequestData
{
    use AsDTO;

    public string $body;

    /** The id of a trip of the writer, from the screen of the trip in the app. Null when the writer attached no trip. */
    public ?int $trip_id = null;
}
