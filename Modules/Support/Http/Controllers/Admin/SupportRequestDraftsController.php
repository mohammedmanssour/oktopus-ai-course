<?php

namespace Modules\Support\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Support\Actions\QueueSupportRequestDraft;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Transformers\SupportRequestDraftTransformer;

class SupportRequestDraftsController extends Controller
{
    /**
     * An admin asks the model for a draft answer to a support request. The run is on the AI queue, so the admin
     * gets 202 with a pending draft at once: no text yet, and the invocation id of the run.
     *
     * The text comes two ways. Each event of the run is broadcast to the private channel of the admin,
     * `admins.{id}`, with that invocation id: the text in parts, each tool call, and the end. And `show` gives
     * the stored draft: completed with its text and usage, or failed with a reason.
     *
     * The draft answer is stored and never sent: the admin corrects it and sends it. It changes no data of a
     * user, so it is not an admin action and has no audit entry: the draft names its admin.
     */
    public function store(Request $request, SupportRequest $supportRequest): JsonResponse
    {
        $draft = QueueSupportRequestDraft::make()->handle($request->user(), $supportRequest);

        return fractal()
            ->item($draft)
            ->transformWith(new SupportRequestDraftTransformer)
            ->respond(202);
    }

    /**
     * One draft answer of the support request, with its status. It reads stored data and makes no request to the
     * AI provider. A client without a WebSocket connection reads the result of the run here.
     */
    public function show(SupportRequest $supportRequest, SupportRequestDraft $draft): JsonResponse
    {
        return fractal()
            ->item($draft)
            ->transformWith(new SupportRequestDraftTransformer)
            ->respond();
    }
}
