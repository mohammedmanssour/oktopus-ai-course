<?php

namespace Modules\Support\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\SupportRequestData;
use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * Stores a support request of a rider or of a driver.
 *
 * The writer and the channel come from the credential of the request (ADR 0001), so a client cannot send a
 * support request for a different user, or name a different app. A trip must be a trip of the writer in that
 * app: a trip that the writer requested, in the user app, or a trip that the writer drove, in the driver app.
 * A trip of another user and a missing trip give the same ModelNotFoundException.
 *
 * The action makes no request to the AI provider. The triage of the new support request is a queued run
 * (TriageNewSupportRequest), so the writer never waits for the model, and a support request is stored also
 * when the AI provider is down.
 */
class CreateSupportRequest
{
    use AsFake,
        AsObject;

    /**
     * @throws ModelNotFoundException when the trip is not a trip of the writer in that app
     */
    public function handle(User $writer, Channel $channel, SupportRequestData $data): SupportRequest
    {
        $trips = match ($channel) {
            Channel::UserApp => $writer->trips(),
            Channel::DriverApp => $writer->drivenTrips(),
            Channel::AdminPanel => throw new LogicException('An admin answers a support request and does not send one.'),
        };

        $trip = $data->trip_id === null ? null : $trips->findOrFail($data->trip_id);

        return SupportRequest::query()->create([
            'user_id' => $writer->id,
            'channel' => $channel,
            'trip_id' => $trip?->id,
            'body' => $data->body,
        ]);
    }
}
