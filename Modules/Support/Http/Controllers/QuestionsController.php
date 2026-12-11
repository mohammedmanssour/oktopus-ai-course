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
     * The user sends one question and gets the answer of the model and its token usage. An AI provider that
     * fails gives 503, and one that does not answer in time gives 504; neither shows what the AI provider said.
     */
    public function store(StoreQuestionRequest $request): JsonResponse
    {
        $answer = AskQuestion::make()->handle($request->user(), $request->validated('question'));

        return fractal()
            ->item($answer)
            ->transformWith(new AskedQuestionTransformer)
            ->respond(201);
    }
}
