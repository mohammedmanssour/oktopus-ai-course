<?php

use Modules\Support\Http\Controllers\ChatController;
use Modules\Support\Http\Controllers\ConversationsController;
use Modules\Support\Http\Controllers\HelpArticlesController;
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
 * A rider reads the stored conversations of the user app: the list, a transcript, and the deletion (ADR 0028). The
 * routes make no request to the AI provider, so they have their own limit, above the limit of the questions: the page
 * polls the transcript while a run is in progress. The binding of `{conversation}` is the check of ADR 0027.
 */
Route::middleware(['user-app', 'throttle:support-conversations'])->group(function () {
    Route::get('support/conversations', [ConversationsController::class, 'index'])->name('support.conversations.index');
    Route::get('support/conversations/{conversation}', [ConversationsController::class, 'show'])->whereUuid('conversation')->name('support.conversations.show');
    Route::delete('support/conversations/{conversation}', [ConversationsController::class, 'destroy'])->whereUuid('conversation')->name('support.conversations.destroy');
});

/**
 * A rider sends a support request. The request itself makes no request to the AI provider, but each new support
 * request gets a triage on the AI queue, and Oktopus pays for it. So the route limits how many support requests
 * one user sends in one hour.
 */
Route::middleware(['user-app', 'throttle:support-requests'])->group(function () {
    Route::post('support/requests', [SupportRequestsController::class, 'store'])->name('support.requests.store');
});

/**
 * A rider searches the help articles by meaning, and reads one article (ADR 0033). The channel of the credential
 * selects the audiences. A search is a request to the embedding model, so it has its own limit; the three apps share
 * it. The read of one article makes no request to the AI provider, so it has no limit of its own.
 */
Route::middleware(['user-app', 'throttle:support-article-searches'])->group(function () {
    Route::get('support/articles', [HelpArticlesController::class, 'index'])->name('support.articles.index');
});

Route::middleware('user-app')->group(function () {
    Route::get('support/articles/{slug}', [HelpArticlesController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('support.articles.show');
});
