<?php

namespace Modules\Support\Events;

/**
 * The queued triage of a new support request gave the priority urgent: a safety report. An admin must read it
 * now, and must not wait for the next time that the admin panel reads the list.
 */
class UrgentSupportRequest extends SupportRequestBroadcast
{
    public function broadcastAs(): string
    {
        return 'support_request.urgent';
    }
}
