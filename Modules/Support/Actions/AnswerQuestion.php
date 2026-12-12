<?php

namespace Modules\Support\Actions;

use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\AnswerData;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;

/**
 * Sends one prompt to SupportAgent and returns its answer with the token usage. The caller builds the prompt:
 * a question of a user (QuestionPrompt) or a support request (SupportRequestPrompt).
 *
 * Each call is one request to the AI provider, and each request costs money. The call has no memory:
 * the model gets the instructions of SupportAgent and this prompt, and nothing from an earlier call.
 * Without a model, the call uses the default model of config/ai.php. A model changes it for this call only.
 * An error of the AI provider becomes an exception of the app, with the error of the provider behind it.
 * The setters change one call: make() gives a new action each time.
 */
class AnswerQuestion
{
    use AsFake,
        AsObject;

    private ?string $model = null;

    /** The model of this call. Null: the default model of config/ai.php. */
    public function usingModel(?string $model): static
    {
        $this->model = $model;

        return $this;
    }

    public function handle(string $prompt): AnswerData
    {
        try {
            $response = (new SupportAgent)->prompt($prompt, model: $this->model);
        } catch (ProviderConnectionException $exception) {
            throw new AiProviderTimeoutException($exception);
        } catch (AiException|RequestException $exception) {
            throw new AiProviderUnavailableException($exception);
        }

        return AnswerData::fromAgentResponse($response);
    }
}
