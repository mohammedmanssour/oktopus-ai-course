<?php

namespace Modules\Support\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Modules\Support\Models\SupportRequestTriage;

/**
 * A broadcast to the admins about one support request, after a queued triage (ADR 0017). Each open admin panel
 * gets it on the private channel `admins.support`.
 *
 * The payload is the same for each event, and a subclass cannot change it: ids, the app of the writer, and what
 * the triage decided. It never has the text of the writer or the summary of the model. A broadcast passes
 * through Reverb to the browser of each admin who listens, and the admin panel reads the text from the API.
 *
 * It is broadcast in the worker that dispatches it (ShouldBroadcastNow), not in a second job: the admin learns
 * about a safety report in the same second.
 */
abstract class SupportRequestBroadcast implements ShouldBroadcastNow
{
    /** The private channel of all the admins. routes/channels.php says who can listen. */
    public const string Channel = 'admins.support';

    public function __construct(public readonly SupportRequestTriage $triage) {}

    /**
     * The name of the event for a client, such as `support_request.urgent`.
     */
    abstract public function broadcastAs(): string;

    final public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(self::Channel);
    }

    /**
     * @return array{support_request_id: int, channel: string, triage_id: int, status: string, failure_reason: ?string, category: ?string, priority: ?string}
     */
    final public function broadcastWith(): array
    {
        return [
            'support_request_id' => $this->triage->support_request_id,
            'channel' => $this->triage->supportRequest->channel->value,
            'triage_id' => $this->triage->id,
            'status' => $this->triage->status->value,
            'failure_reason' => $this->triage->failure_reason?->value,
            'category' => $this->triage->category?->value,
            'priority' => $this->triage->priority?->value,
        ];
    }
}
