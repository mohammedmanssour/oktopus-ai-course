<?php

namespace Modules\Support\Events;

use Illuminate\Queue\SerializesModels;
use Modules\Support\Models\SupportRequest;

/**
 * A rider or a driver sent a support request: it is stored, and it has no triage yet.
 */
class SupportRequestCreated
{
    use SerializesModels;

    public function __construct(public readonly SupportRequest $supportRequest) {}
}
