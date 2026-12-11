<?php

namespace Modules\Support\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\AnswerData;

/**
 * Sends one question to the model and returns its answer with the token usage.
 *
 * Each call is one request to the AI provider, and each request costs money. The call has no memory:
 * the model gets the instructions of SupportAgent and this question, and nothing from an earlier call.
 * An error of the AI provider is thrown to the caller.
 */
class AnswerQuestion
{
    use AsFake,
        AsObject;

    public function handle(string $question): AnswerData
    {
        $response = (new SupportAgent)->prompt($question);

        return AnswerData::fromAgentResponse($response);
    }
}
