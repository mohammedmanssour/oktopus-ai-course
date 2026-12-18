<?php

namespace Modules\Support\Events;

/**
 * The queued triage of a new support request failed: the model gave no usable answer, or the AI provider was
 * down for each try. Nothing sorted the support request, so an admin must read it now. It can be a safety report.
 */
class SupportRequestNeedsAHuman extends SupportRequestBroadcast
{
    public function broadcastAs(): string
    {
        return 'support_request.needs_a_human';
    }
}
