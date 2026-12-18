<?php

namespace Modules\Support\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Laravel\Ai\Events\StepCompleted;
use Modules\Support\Events\SupportRequestCreated;
use Modules\Support\Listeners\RecordStepTokenUsage;
use Modules\Support\Listeners\TriageNewSupportRequest;

class EventServiceProvider extends ServiceProvider
{
    /**
     * @var array<string, array<int, string>>
     */
    protected $listen = [
        StepCompleted::class => [RecordStepTokenUsage::class],
        SupportRequestCreated::class => [TriageNewSupportRequest::class],
    ];

    /**
     * Indicates if events should be discovered.
     *
     * @var bool
     */
    protected static $shouldDiscoverEvents = false;
}
