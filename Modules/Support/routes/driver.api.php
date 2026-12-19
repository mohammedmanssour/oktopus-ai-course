<?php

use Modules\Support\Http\Controllers\ChatController;
use Modules\Support\Http\Controllers\SupportRequestsController;

/**
 * A driver asks the assistant in the driver app. It is the chat route of the user app with a different credential:
 * the controller reads the channel from the credential, so the agent gets the tool set of a driver (ADR 0020), and
 * an attached trip must be a trip that the driver drove. The two chat routes share the limit and the daily token
 * budget of each user: a user who rides and drives does not get two.
 */
Route::middleware(['driver-app', 'throttle:support-questions'])->group(function () {
    Route::post('support/chat', ChatController::class)->name('support.chat');
});

/**
 * A driver sends a support request from the driver app. It is the route of the user app with a different
 * credential: the controller reads the channel from the credential, and a trip must be a trip that the driver
 * drove. The two routes share one limit for each user.
 */
Route::middleware(['driver-app', 'throttle:support-requests'])->group(function () {
    Route::post('support/requests', [SupportRequestsController::class, 'store'])->name('support.requests.store');
});
