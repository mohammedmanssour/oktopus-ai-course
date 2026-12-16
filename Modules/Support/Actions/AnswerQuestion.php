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
use Modules\Users\Models\User;

/**
 * Sends one prompt to SupportAgent and returns its answer with the token usage. The caller builds the prompt:
 * a question of a user (QuestionPrompt) or a support request (SupportRequestPrompt).
 *
 * With a user, the agent gets the tools that read the data of that user, and the caller decides who that is.
 * Without a user, the agent has no tools. Each call is one run of the agent: one request to the AI provider,
 * plus one for each round of tool calls, at most SupportAgent::MaxSteps, and each request costs money. An answer
 * at the step limit has `is_complete` false and `reached_step_limit` true in its meta. The call has no memory:
 * the model gets the instructions of SupportAgent and this prompt, and nothing from an earlier call.
 * Without a model, the call uses the default model of config/ai.php. A model changes it for this call only.
 * An error of the AI provider becomes an exception of the app, with the error of the provider behind it.
 */
class AnswerQuestion
{
    use AsFake,
        AsObject;

    public function handle(string $prompt, ?string $model = null, ?User $user = null): AnswerData
    {
        try {
            $response = (new SupportAgent($user))->prompt($prompt, model: $model);
        } catch (ProviderConnectionException $exception) {
            throw new AiProviderTimeoutException($exception);
        } catch (AiException|RequestException $exception) {
            throw new AiProviderUnavailableException($exception);
        }

        return AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps);
    }
}
