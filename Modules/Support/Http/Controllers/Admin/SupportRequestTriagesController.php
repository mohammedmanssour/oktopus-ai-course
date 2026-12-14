<?php

namespace Modules\Support\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Transformers\SupportRequestTriageTransformer;

class SupportRequestTriagesController extends Controller
{
    /**
     * An admin asks the model for a new triage of a support request, and gets it with its token usage. The new
     * triage becomes the current one, and the triages before it stay.
     *
     * It changes no data of a user, so it is not an admin action and has no audit entry. An AI provider that
     * fails gives 503, and one that does not answer in time gives 504. The two store no triage.
     * Two answers that are not valid give 201 with a triage of the status `failed`: the app stored it, and the
     * list puts the support request first.
     */
    public function store(SupportRequest $supportRequest): JsonResponse
    {
        $triage = TriageSupportRequest::make()->handle($supportRequest);

        return fractal()
            ->item($triage)
            ->transformWith(new SupportRequestTriageTransformer)
            ->respond(201);
    }
}
