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

    private ?string $model = null;

    private ?User $user = null;

    private ?User $tokenUser = null;

    private Channel $channel = Channel::UserApp;

    private ?Conversation $conversation = null;

    private ?TurnChunks $turn = null;

    /** The model of this call. Null: the default model of config/ai.php. */
    public function usingModel(?string $model): static
    {
        $this->model = $model;

        return $this;
    }

    /** The user whose data the tools read. Null: the agent has no tools. */
    public function actingFor(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    /** The user whose daily token budget pays for the run. Null: the run uses no budget. */
    public function countingTokensFor(?User $tokenUser): static
    {
        $this->tokenUser = $tokenUser;

        return $this;
    }

    /** The app of the user. Without this call, it is the user app. */
    public function onChannel(Channel $channel): static
    {
        $this->channel = $channel;

        return $this;
    }

    /** The conversation that the run continues. Without this call, the run has no history. */
    public function continuing(Conversation $conversation): static
    {
        $this->conversation = $conversation;

        return $this;
    }

    /** The chunks that the prompt has. The search tool adds the chunks of each search to the same object. */
    public function withTurn(TurnChunks $turn): static
    {
        $this->turn = $turn;

        return $this;
    }

    public function handle(string $prompt): StreamableAgentResponse
    {
        $agent = new SupportAgent($this->user, $this->channel, SupportTask::Answer, $this->turn);

        if ($this->conversation !== null) {
            $agent->continues($this->conversation);
        }

        if ($this->tokenUser !== null) {
            $agent->countsTokensFor($this->tokenUser);
        }

        return $agent->stream($prompt, model: $this->model);
    }
}
