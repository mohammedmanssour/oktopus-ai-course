<?php

namespace Modules\Support\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Support\Actions\AskQuestion;
use Modules\Support\Http\Requests\StoreQuestionRequest;
use Modules\Support\Transformers\AskedQuestionTransformer;

class QuestionsController extends Controller
{
    /**
     * The user sends one question, with the trip it is about or without one, and gets the answer of the model,
     * its token usage, and what is left of their daily token budget. A trip of another user and a missing trip
     * give 404. A user at the budget gets 429. An AI provider that fails gives 503, and one that does not answer
     * in time gives 504; neither shows what the AI provider said.
     */
    public function store(StoreQuestionRequest $request): JsonResponse
    {
        $asked = AskQuestion::make()->handle($request->user(), $request->toDTO());

        return fractal()
            ->item($asked)
            ->transformWith(new AskedQuestionTransformer)
            ->respond(201);
    }
}
