<?php

use Modules\Support\Http\Controllers\ChatController;
use Modules\Support\Http\Controllers\ConversationsController;
use Modules\Support\Http\Controllers\HelpArticlesController;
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
 * A driver reads the stored conversations of the driver app. They are the routes of the user app with a different
 * credential: a conversation of the user app is not found here (ADR 0027).
 */
Route::middleware(['driver-app', 'throttle:support-conversations'])->group(function () {
    Route::get('support/conversations', [ConversationsController::class, 'index'])->name('support.conversations.index');
    Route::get('support/conversations/{conversation}', [ConversationsController::class, 'show'])->whereUuid('conversation')->name('support.conversations.show');
    Route::delete('support/conversations/{conversation}', [ConversationsController::class, 'destroy'])->whereUuid('conversation')->name('support.conversations.destroy');
});

/**
 * A driver sends a support request from the driver app. It is the route of the user app with a different
 * credential: the controller reads the channel from the credential, and a trip must be a trip that the driver
 * drove. The two routes share one limit for each user.
 */
Route::middleware(['driver-app', 'throttle:support-requests'])->group(function () {
    Route::post('support/requests', [SupportRequestsController::class, 'store'])->name('support.requests.store');
});

/**
 * A driver searches the help articles by meaning, and reads one article (ADR 0033). The channel of the credential
 * selects the audiences. A search is a request to the embedding model, so it has its own limit; the three apps share
 * it. The read of one article makes no request to the AI provider, so it has no limit of its own.
 */
Route::middleware(['driver-app', 'throttle:support-article-searches'])->group(function () {
    Route::get('support/articles', [HelpArticlesController::class, 'index'])->name('support.articles.index');
});

Route::middleware('driver-app')->group(function () {
    Route::get('support/articles/{slug}', [HelpArticlesController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('support.articles.show');
});
