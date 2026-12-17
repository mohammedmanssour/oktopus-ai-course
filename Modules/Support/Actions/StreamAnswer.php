<?php

namespace Modules\Support\Actions;

use Laravel\Ai\Responses\StreamableAgentResponse;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportAgent;
use Modules\Users\Models\User;

/**
 * Sends one prompt to SupportAgent and returns the answer as a stream: the events of the run, step by step, while
 * the model writes. It is the stream form of AnswerQuestion: the same agent, the same tools for the user, the same
 * step limit, and the same tokens.
 *
 * The run starts when something reads the stream, not when this action returns. So an error of the AI provider
 * comes while the stream is read, and the reader maps it with AnswerQuestion::providerError().
 *
 * With a token user, each step of the run counts in the daily token budget of that user when the step ends
 * (RecordStepTokenUsage), also when the reader stops before the end. Without one, the run uses no budget: the eval
 * reads the stream that way. The action logs nothing: StreamQuestion does that for a question of a user.
 */
class StreamAnswer
{
    use AsFake,
        AsObject;

    public function handle(string $prompt, ?string $model = null, ?User $user = null, ?User $tokenUser = null): StreamableAgentResponse
    {
        $agent = new SupportAgent($user);

        if ($tokenUser !== null) {
            $agent->countsTokensFor($tokenUser);
        }

        return $agent->stream($prompt, model: $model);
    }
}
