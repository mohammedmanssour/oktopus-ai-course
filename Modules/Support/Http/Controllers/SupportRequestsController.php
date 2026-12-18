<?php

namespace Modules\Support\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Support\Actions\CreateSupportRequest;
use Modules\Support\Events\SupportRequestCreated;
use Modules\Support\Http\Requests\StoreSupportRequestRequest;
use Modules\Support\Transformers\SentSupportRequestTransformer;
use Modules\Users\Data\CredentialData;

class SupportRequestsController extends Controller
{
    /**
     * A rider in the user app, or a driver in the driver app, sends a support request, with the trip it is about
     * or without one, and gets what Oktopus stored. The writer and the app come from the credential. A trip of
     * another user and a missing trip give 404.
     *
     * The request makes no request to the AI provider. SupportRequestCreated puts the triage on the AI queue, so
     * the writer gets 201 also when the AI provider is down.
     */
    public function store(StoreSupportRequestRequest $request): JsonResponse
    {
        $credential = $request->credential();
        assert($credential instanceof CredentialData);

        $supportRequest = CreateSupportRequest::make()->handle($credential->user, $credential->channel, $request->toDTO());
        event(new SupportRequestCreated($supportRequest));

        return fractal()
            ->item($supportRequest)
            ->transformWith(new SentSupportRequestTransformer)
            ->respond(201);
    }
}
