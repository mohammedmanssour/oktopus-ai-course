<?php

namespace Modules\Support\Http\Controllers;

use Illuminate\Routing\Controller;
use Modules\Support\Actions\StreamQuestion;
use Modules\Support\Http\Requests\StoreChatMessageRequest;
use Symfony\Component\HttpFoundation\Response;

class ChatController extends Controller
{
    /**
     * The chat page sends the body of `useChat` of the Vercel AI SDK, with the trip the question is about or without
     * one. The question is the text of the last message of the user: no other message of the body is read. The user
     * gets the answer as a stream, in the UI message stream protocol of the Vercel AI SDK: the steps, each tool call
     * with its arguments and result, and the text in parts. The `finish` part has the token usage, `isComplete`,
     * and `tokensLeftToday`. No part names the model.
     *
     * The checks run before the stream: a trip of another user and a missing trip give 404, and a user at the budget
     * gets 429, as on the questions route. After the status 200, an error of the AI provider is one `error` part with
     * the text "An error occurred.", and the stream ends.
     *
     * A user who closes the stream stops the run. Each step that ended is in the daily token budget of the user.
     */
    public function __invoke(StoreChatMessageRequest $request): Response
    {
        return StreamQuestion::make()->handle($request->user(), $request->toDTO())->toResponse($request);
    }
}
