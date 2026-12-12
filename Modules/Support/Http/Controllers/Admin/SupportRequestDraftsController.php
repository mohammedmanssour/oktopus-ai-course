<?php

namespace Modules\Support\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Support\Actions\DraftSupportRequestAnswer;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Transformers\SupportRequestDraftTransformer;

class SupportRequestDraftsController extends Controller
{
    /**
     * An admin asks the model for a draft answer to a support request, and gets it with its token usage.
     * The draft answer is stored and never sent: the admin corrects it and sends it.
     *
     * It changes no data of a user, so it is not an admin action and has no audit entry: the draft names
     * its admin. An AI provider that fails gives 503, and one that does not answer in time gives 504.
     * A draft answer that stopped at the output limit gives 201 with is_complete false.
     */
    public function store(Request $request, SupportRequest $supportRequest): JsonResponse
    {
        $draft = DraftSupportRequestAnswer::make()->handle($request->user(), $supportRequest);

        return fractal()
            ->item($draft)
            ->transformWith(new SupportRequestDraftTransformer)
            ->respond(201);
    }
}
