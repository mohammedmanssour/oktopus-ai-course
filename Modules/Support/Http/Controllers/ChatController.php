<?php

namespace Modules\Support\Http\Controllers;

use Illuminate\Routing\Controller;
use Modules\Support\Actions\StreamQuestion;
use Modules\Support\Http\Requests\StoreChatMessageRequest;
use Modules\Users\Data\CredentialData;
use Symfony\Component\HttpFoundation\Response;

class ChatController extends Controller
{
    /**
     * A rider asks in the user app, and a driver asks in the driver app: the two routes use this controller. The user
     * and the channel come from the credential, and the channel selects the trips that the user can attach and the
     * tool set of the agent (ADR 0020).
     *
     * The chat page sends the body of `useChat` of the Vercel AI SDK, with the trip the question is about or without
     * one. The question is the text of the last message of the user: no other message of the body is read. The user
     * gets the answer as a stream, in the UI message stream protocol of the Vercel AI SDK: the steps, each tool call
     * with its arguments and result, and the text in parts. The `finish` part has the token usage, `isComplete`,
     * and `tokensLeftToday`. No part names the model.
     *
     * The checks run before the stream: a trip of another user and a missing trip give 404, and a user at the budget
     * gets 429, as on the questions route. A `conversation_id` must name a conversation of the user in this app: a
     * conversation of a different user, of the other app, a deleted one, and an unknown id give the same 404 (ADR
     * 0027). After the status 200, an error of the AI provider is one `error` part with
     * the text "An error occurred.", and the stream ends.
     *
     * A user who closes the stream does not stop the run (ADR 0028). The run completes, the conversation stores the
     * turn, and each step is in the daily token budget of the user. The client reads the turn from the transcript.
     */
    public function __invoke(StoreChatMessageRequest $request): Response
    {
        $credential = $request->credential();
        assert($credential instanceof CredentialData);

        return StreamQuestion::make()->handle($credential->user, $request->toDTO(), $credential->channel)->toResponse($request);
    }
}
