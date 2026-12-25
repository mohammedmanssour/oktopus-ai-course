<?php

namespace Modules\Support\Actions;

use Laravel\Ai\Responses\StreamableAgentResponse;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Enums\SupportTask;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * Sends one prompt to SupportAgent and returns the answer as a stream: the events of the run, step by step, while
 * the model writes. It is the stream form of AnswerQuestion for a direct answer: the same agent, the same tool set
 * of the channel, the same step limit, and the same tokens. A stream is always a direct answer to a user: a queued
 * draft is broadcast by QueueSupportRequestDraft.
 *
 * The run starts when something reads the stream, not when this action returns. So an error of the AI provider
 * comes while the stream is read, and the reader maps it with AnswerQuestion::providerError().
 *
 * With a token user, each step of the run counts in the daily token budget of that user when the step ends
 * (RecordStepTokenUsage), also when the reader stops before the end. Without one, the run uses no budget: the eval
 * reads the stream that way. The action logs nothing: StreamQuestion does that for a question of a user.
 *
 * With a conversation, the model gets the history of the conversation before the prompt, and the SDK stores the
 * turn in the conversation after the stream ends (SupportAgent::continues(), ADR 0026).
 *
 * With the chunks of the turn (TurnChunks, ADR 0042), the search tool of the agent adds the chunks of each search to
 * them while the stream is read. The caller reads the articles of the turn from the same object after the stream.
 */
class StreamAnswer
{
    use AsFake,
        AsObject;

    public function handle(
        string $prompt,
        ?string $model = null,
        ?User $user = null,
        ?User $tokenUser = null,
        Channel $channel = Channel::UserApp,
        ?Conversation $conversation = null,
        ?TurnChunks $turn = null,
    ): StreamableAgentResponse {
        $agent = new SupportAgent($user, $channel, SupportTask::Answer, $turn);

        if ($conversation !== null) {
            $agent->continues($conversation);
        }

        if ($tokenUser !== null) {
            $agent->countsTokensFor($tokenUser);
        }

        return $agent->stream($prompt, model: $model);
    }
}
