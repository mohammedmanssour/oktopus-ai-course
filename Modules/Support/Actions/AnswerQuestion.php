<?php

namespace Modules\Support\Actions;

use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Data\AnswerData;
use Modules\Support\Enums\SupportTask;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use Throwable;

/**
 * Sends one prompt to SupportAgent and returns its answer with the token usage. The caller builds the prompt:
 * a question of a user (QuestionPrompt) or a support request (SupportRequestPrompt).
 *
 * With a user, the agent gets the tool set of the channel and the task (ToolSet, ADR 0020), and each tool reads the
 * data of that user. The caller decides the user, the channel, and the task. Without a user, the agent has no tools.
 * The token user is a second decision: with one, each step of the run counts in the daily token budget of that user
 * when the step ends (RecordStepTokenUsage); without one, the run uses no budget, as a draft answer does. Each call is one run of the agent: one request to the AI provider,
 * plus one for each round of tool calls, at most SupportAgent::MaxSteps, and each request costs money. An answer
 * at the step limit has `is_complete` false and `reached_step_limit` true in its meta. Without a conversation,
 * the call has no memory: the model gets the instructions of SupportAgent and this prompt, and nothing from an
 * earlier call. With a conversation, the model gets its history before the prompt.
 * Without a model, the call uses the default model of config/ai.php. A model changes it for this call only.
 * A direct answer gives its sources for the reader of the channel, and its text has no marker (ADR 0035). A source
 * is shown only when the turn retrieved it (ADR 0041), so the caller gives the chunks of the turn (TurnChunks): the
 * chunks that it put in the prompt. The search tool adds the chunks of each search of the model to the same object
 * (ADR 0042), and the sources are read from the two. The caller can read the count of the searches from it after
 * the run. A draft answer keeps its markers in the text, for the admin.
 * An error of the AI provider becomes an exception of the app, with the error of the provider behind it.
 * The setters change one call: make() gives a new action each time.
 */
class AnswerQuestion
{
    use AsFake,
        AsObject;

    private ?string $model = null;

    private ?User $user = null;

    private ?User $tokenUser = null;

    private Channel $channel = Channel::UserApp;

    private SupportTask $task = SupportTask::Answer;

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

    /** The user whose daily token budget pays for the run. Without this call, the run uses no budget. */
    public function countingTokensFor(User $tokenUser): static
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

    /** A direct answer or a draft answer. Without this call, it is a direct answer. */
    public function forTask(SupportTask $task): static
    {
        $this->task = $task;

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

    public function handle(string $prompt): AnswerData
    {
        $turn = $this->turn ?? TurnChunks::none();
        $agent = new SupportAgent($this->user, $this->channel, $this->task, $turn);

        if ($this->conversation !== null) {
            $agent->continues($this->conversation);
        }

        if ($this->tokenUser !== null) {
            $agent->countsTokensFor($this->tokenUser);
        }

        try {
            $response = $agent->prompt($prompt, model: $this->model);
        } catch (AiException|RequestException $exception) {
            throw self::providerError($exception);
        }

        return AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps, $this->task === SupportTask::Answer ? $this->channel : null, $turn->articles());
    }

    /**
     * The exception of the app for an error of the AI provider: a 504 when the provider did not answer in time,
     * a 503 when it refused the request or failed. The error of the provider stays behind it, for the log.
     * Another exception is not an error of the provider, and it comes back unchanged.
     */
    public static function providerError(Throwable $exception): Throwable
    {
        return match (true) {
            $exception instanceof ProviderConnectionException => new AiProviderTimeoutException($exception),
            $exception instanceof AiException, $exception instanceof RequestException => new AiProviderUnavailableException($exception),
            default => $exception,
        };
    }
}
