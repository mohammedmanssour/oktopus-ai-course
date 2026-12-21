<?php

namespace Modules\Support\Tests\Support;

use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Models\StoredConversation;
use Modules\Trips\Models\Trip;

/**
 * Stores faked turns in a conversation through the SDK, as a real run stores them: SupportAgent with the fake of the
 * SDK continues the conversation, and the middleware of the SDK writes the rows.
 */
trait StoresTurns
{
    /**
     * Turn n asks "Question n?", and the answer is "Answer n.". With a trip, each turn first calls LookupTrip.
     */
    protected function storeTurns(StoredConversation $stored, int $turns, ?Trip $trip = null, int $from = 1): void
    {
        for ($turn = $from; $turn < $from + $turns; $turn++) {
            SupportAgent::fake($trip === null ? ["Answer {$turn}."] : [new ToolCall("call-{$turn}", 'LookupTrip', ['trip_id' => $trip->id]), "Answer {$turn}."]);

            (new SupportAgent($stored->user, $stored->channel))
                ->continues(new Conversation($stored->id))
                ->prompt("Question {$turn}?");
        }
    }
}
