<?php

use Modules\Support\Http\Controllers\Admin\SupportRequestDraftsController;
use Modules\Support\Http\Controllers\Admin\SupportRequestsController;
use Modules\Support\Http\Controllers\Admin\SupportRequestTriagesController;

/**
 * The list reads stored data and makes no request to the AI provider, so it has no limit of its own.
 */
Route::middleware('admin-panel')->group(function () {
    Route::get('support/requests', [SupportRequestsController::class, 'index'])->name('support.requests.index');
});

/**
 * Each draft answer is a request to the AI provider, and Oktopus pays for it. So the route limits how many
 * draft answers one admin asks for in one hour.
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
