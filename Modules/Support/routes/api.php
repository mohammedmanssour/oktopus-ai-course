<?php

use Modules\Support\Http\Controllers\QuestionsController;

/**
 * Each question is a request to the AI provider, and each request costs money. So the route checks the
 * user-app channel (ADR 0001) and limits how many questions one user sends in one hour.
 */
Route::middleware(['user-app', 'throttle:support-questions'])->group(function () {
    Route::post('support/questions', [QuestionsController::class, 'store'])->name('support.questions.store');
});
