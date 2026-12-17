<?php

use Modules\Support\Http\Controllers\Admin\SupportRequestDraftsController;
use Modules\Support\Http\Controllers\Admin\SupportRequestsController;
use Modules\Support\Http\Controllers\Admin\SupportRequestTriagesController;

/**
 * The list and one draft answer read stored data and make no request to the AI provider, so they have no limit
 * of their own. The draft must be a draft of the support request in the URL.
 */
Route::middleware('admin-panel')->group(function () {
    Route::get('support/requests', [SupportRequestsController::class, 'index'])->name('support.requests.index');
    Route::get('support/requests/{supportRequest}/drafts/{draft}', [SupportRequestDraftsController::class, 'show'])->whereNumber(['supportRequest', 'draft'])->scopeBindings()->name('support.requests.drafts.show');
});

/**
 * Each draft answer is a run of the agent on the AI queue, and Oktopus pays for it. So the route limits how
 * many draft answers one admin asks for in one hour.
 */
Route::middleware(['admin-panel', 'throttle:support-drafts'])->group(function () {
    Route::post('support/requests/{supportRequest}/drafts', [SupportRequestDraftsController::class, 'store'])->whereNumber('supportRequest')->name('support.requests.drafts.store');
});

/**
 * Each triage is a request to the AI provider also. It has its own limit, so an admin who asks for many
 * triages can still ask for a draft answer.
 */
Route::middleware(['admin-panel', 'throttle:support-triages'])->group(function () {
    Route::post('support/requests/{supportRequest}/triages', [SupportRequestTriagesController::class, 'store'])->whereNumber('supportRequest')->name('support.requests.triages.store');
});
