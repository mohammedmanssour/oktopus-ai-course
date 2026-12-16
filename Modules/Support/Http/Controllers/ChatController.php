<?php

namespace Modules\Support\Http\Controllers;

use Illuminate\Routing\Controller;
use Modules\Support\Actions\StreamQuestion;
use Modules\Support\Http\Requests\StoreQuestionRequest;
use Symfony\Component\HttpFoundation\Response;

class ChatController extends Controller
{
    /**
     * The user sends one question, with the trip it is about or without one, and gets the answer as a stream, in
     * the UI message stream protocol of the Vercel AI SDK: the steps, each tool call with its arguments and result,
     * the text in parts, and the token usage at the end. No part names the model.
     *
     * The checks run before the stream: a trip of another user and a missing trip give 404, and a user at the budget
     * gets 429, as on the questions route. After the status 200, an error of the AI provider is one `error` part with
     * the text "An error occurred.", and the stream ends.
     *
     * Without `X-Accel-Buffering: no`, a proxy such as nginx can hold each part, and the client gets the whole
     * stream at the end of the run. The protocol of the SDK does not send the header, so the route adds it.
     */
    public function __invoke(StoreQuestionRequest $request): Response
    {
        $response = StreamQuestion::make()->handle($request->user(), $request->toDTO())
            ->usingVercelDataProtocol()
            ->toResponse($request);

        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }
}
