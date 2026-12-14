<?php

namespace Modules\Support\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use Modules\Support\Http\Requests\IndexSupportRequestsRequest;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Transformers\SupportRequestTransformer;

class SupportRequestsController extends Controller
{
    /**
     * An admin lists the support requests, 20 for each page, each with its current triage. The most urgent
     * one is first. With `category` or `priority`, only the support requests whose current triage has that value.
     *
     * The list reads stored triages. It makes no request to the AI provider, so it costs nothing and it does
     * not fail when the AI provider fails.
     */
    public function index(IndexSupportRequestsRequest $request): JsonResponse
    {
        $supportRequests = SupportRequest::query()
            ->triagedAs($request->toDTO())
            ->mostUrgentFirst()
            ->with('latestTriage')
            ->paginate(20);

        return fractal()
            ->collection($supportRequests)
            ->transformWith(new SupportRequestTransformer)
            ->paginateWith(new IlluminatePaginatorAdapter($supportRequests))
            ->respond();
    }
}
