<?php

use Modules\Support\Http\Controllers\ChatController;
use Modules\Support\Http\Controllers\QuestionsController;

/**
 * Each question is a request to the AI provider, and each request costs money. So the routes check the
 * user-app channel (ADR 0001) and limit how many questions one user sends in one hour. The two routes share
 * the limit: a question costs the same in a stream and in one JSON response.
 */
Route::middleware(['user-app', 'throttle:support-questions'])->group(function () {
    Route::post('support/questions', [QuestionsController::class, 'store'])->name('support.questions.store');
    Route::post('support/chat', ChatController::class)->name('support.chat');
});
