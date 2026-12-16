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
 * comes while the stream is read, and the reader maps it with AnswerQuestion::providerError(). The action records
 * nothing and logs nothing: StreamQuestion does that for a question of a user, and the eval reads the stream
 * without a budget.
 */
class StreamAnswer
{
    use AsFake,
        AsObject;

    private ?string $model = null;

    private ?User $user = null;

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

    public function handle(string $prompt): StreamableAgentResponse
    {
        return (new SupportAgent($this->user))->stream($prompt, model: $this->model);
    }
}
