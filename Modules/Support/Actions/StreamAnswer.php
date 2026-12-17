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

    private ?string $model = null;

    private ?User $user = null;

    private ?User $tokenUser = null;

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

    public function handle(string $prompt): StreamableAgentResponse
    {
        $agent = new SupportAgent($this->user);

        if ($this->tokenUser !== null) {
            $agent->countsTokensFor($this->tokenUser);
        }

        return $agent->stream($prompt, model: $this->model);
    }
}
