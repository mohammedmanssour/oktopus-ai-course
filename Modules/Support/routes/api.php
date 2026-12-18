<?php

use Modules\Support\Http\Controllers\ChatController;
use Modules\Support\Http\Controllers\QuestionsController;
use Modules\Support\Http\Controllers\SupportRequestsController;

/**
 * Each question is a request to the AI provider, and each request costs money. So the routes check the
 * user-app channel (ADR 0001) and limit how many questions one user sends in one hour. The two routes share
 * the limit: a question costs the same in a stream and in one JSON response.
 */
Route::middleware(['user-app', 'throttle:support-questions'])->group(function () {
    Route::post('support/questions', [QuestionsController::class, 'store'])->name('support.questions.store');
    Route::post('support/chat', ChatController::class)->name('support.chat');
});

/**
 * A rider sends a support request. The request itself makes no request to the AI provider, but each new support
 * request gets a triage on the AI queue, and Oktopus pays for it. So the route limits how many support requests
 * one user sends in one hour.
 */
Route::middleware(['user-app', 'throttle:support-requests'])->group(function () {
    Route::post('support/requests', [SupportRequestsController::class, 'store'])->name('support.requests.store');
});
