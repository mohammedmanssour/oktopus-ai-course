<?php

namespace Modules\Support\Actions;

use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Data\TriageData;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;

/**
 * Sends one prompt to SupportRequestTriageAgent and returns its triage as typed data, with the token usage.
 * The caller builds the prompt (TriagePrompt).
 *
 * Each call is one request to the AI provider, and each request costs money. Without a model, the call uses
 * the default model of config/ai.php. A model changes it for this call only.
 * An error of the AI provider becomes an exception of the app, with the error of the provider behind it.
 * An answer that is cut, refused, or not valid throws TriageNotValidException (TriageData::fromAgentResponse()).
 */
class WriteTriage
{
    use AsFake,
        AsObject;

    public function handle(string $prompt, ?string $model = null): TriageData
    {
        try {
            $response = (new SupportRequestTriageAgent)->prompt($prompt, model: $model);
        } catch (ProviderConnectionException $exception) {
            throw new AiProviderTimeoutException($exception);
        } catch (AiException|RequestException $exception) {
            throw new AiProviderUnavailableException($exception);
        }

        return TriageData::fromAgentResponse($response);
    }
}
