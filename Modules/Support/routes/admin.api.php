<?php

use Modules\Support\Http\Controllers\Admin\SupportRequestDraftsController;

/**
 * Each draft answer is a request to the AI provider, and Oktopus pays for it. So the route limits how many
 * draft answers one admin asks for in one hour.
 */
Route::middleware(['admin-panel', 'throttle:support-drafts'])->group(function () {
    Route::post('support/requests/{supportRequest}/drafts', [SupportRequestDraftsController::class, 'store'])->whereNumber('supportRequest')->name('support.requests.drafts.store');
});
