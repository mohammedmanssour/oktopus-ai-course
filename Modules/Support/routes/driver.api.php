<?php

use Modules\Support\Http\Controllers\SupportRequestsController;

/**
 * A driver sends a support request from the driver app. It is the route of the user app with a different
 * credential: the controller reads the channel from the credential, and a trip must be a trip that the driver
 * drove. The two routes share one limit for each user.
 */
Route::middleware(['driver-app', 'throttle:support-requests'])->group(function () {
    Route::post('support/requests', [SupportRequestsController::class, 'store'])->name('support.requests.store');
});
