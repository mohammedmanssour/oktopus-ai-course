<?php

namespace Modules\Support\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\ConversationLock;
use Modules\Support\Data\AnswerData;
use Modules\Support\Data\QuestionData;
use Modules\Support\Exceptions\ConversationBusyException;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Jobs\SummarizeConversationJob;
use Modules\Support\Streaming\SupportChatProtocol;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use Throwable;

/**
 * Answers one turn of a stored conversation as a stream, inside the daily token budget of the user (ADR 0026). It
 * is the stream form of AskQuestion: the same checks, the same agent, the same count of the tokens, and the same log
 * lines. The channel comes from the credential of the request: it selects the trips that the user can attach and the
 * tool set.
 *
 * A question without a conversation id starts a conversation. A question with one continues it: the server reads
 * the history from the store, and no message of the client reaches the model.
 *
 * The sequence is the contract. Each check runs before the stream exists, so the route can answer with a status and the
 * model gets no request:
 * 1. A conversation that is not a conversation of this user in this app throws ModelNotFoundException: 404 (ADR
 *    0027). A conversation of a different user, of the other app, a deleted one, and an unknown id get the same 404.
 * 2. A conversation with a run in progress throws ConversationBusyException: 409 `conversation_busy`. The lock comes
 *    before the read of the history, so the history has each turn of the run that held it.
 * 3. PrepareQuestion: a trip of another user (404), a full conversation (409 `conversation_full`), and a user at the
 *    budget (429). Between the trip check and the other two, it retrieves the help articles of the question (ADR
 *    0034): the prompt holds them, and the log line of the answer names them.
 * A new conversation gets its row and its lock after the checks, so a refused question writes no row. After that,
 * the route sends the status 200 and the stream starts. An error of the AI provider after the start cannot change
 * the status: it becomes a part of the stream.
 *
 * The lock is released when the stream ends: in then() after the SDK stored the turn, in catch(), and in the protocol
 * when the parts end for a different reason. Its lifetime is the last guard (ConversationLock).
 *
 * The action records no usage. The agent counts its tokens for this user, and RecordStepTokenUsage adds each step
 * to the budget when the step ends. A user who closes the stream does not end the run (SupportChatProtocol, ADR
 * 0028): the run completes, each step counts, the SDK stores the turn, and the log has the line of the answer.
 *
 * After the last event of the run (then()), the action writes the log lines, gives the protocol the values of the
 * `finish` part with the sources of the answer (ADR 0035) and the flag of a refusal (ADR 0041), and puts
 * SummarizeConversationJob on the AI queue. A source is an article of the help articles of this turn: the block of
 * the prompt, and the result of each search of the model (TurnChunks, ADR 0042).
 * `contextShare` is the share of the context limit that the stored conversation uses after the turn (ContextLimit, ADR
 * 0022). A run that fails after the start writes a warning with the user and the class of the exception (catch()).
 *
 * The chat route and the conversation script (RunConversationScript) ask through this action, so an eval measures
 * the path of the route. A script gives the moment of each turn and the model, its run can use no budget, and it
 * makes the summary itself between two turns.
 */
class StreamQuestion
{
    use AsFake,
        AsObject;

    /**
     * @param  ?CarbonImmutable  $askedAt  the moment of the question; null for now
     * @param  ?string  $model  the model that answers; null for the default model
     * @param  bool  $countBudget  false for a run that uses no daily token budget: no check, and no step counts
     * @param  bool  $queueSummary  false for a caller that makes the conversation summary itself
     *
     * @throws ModelNotFoundException when the conversation or the trip is not found
     * @throws ConversationBusyException when a run of the conversation is in progress
     * @throws ConversationFullException when the context of the turn is above the context limit
     * @throws TokenBudgetExceededException when the user used the daily token budget
     */
    public function handle(
        User $user,
        QuestionData $question,
        Channel $channel = Channel::UserApp,
        ?CarbonImmutable $askedAt = null,
        ?string $model = null,
        bool $countBudget = true,
        bool $queueSummary = true,
    ): StreamableAgentResponse {
        $stored = $question->conversation_id === null ? null : LoadConversation::make()->find($user, $channel, $question->conversation_id);
        $lock = $stored === null ? null : ConversationLock::take($stored->id);

        try {
            $conversation = $stored === null ? null : LoadConversation::make()->handle($stored);
            $prepared = PrepareQuestion::make()->handle($user, $question, $channel, $conversation, $askedAt, $countBudget);

            if ($conversation === null) {
                $conversation = StartConversation::make()->handle($user, $channel, $question->question);
                $lock = ConversationLock::take($conversation->id);
            }

            $turn = TurnChunks::ofRetrieved($prepared->articles);

            $protocol = app(SupportChatProtocol::class)
                ->forConversation($conversation->id)
                ->whenTheStreamEnds(fn () => $lock->release());

            return StreamAnswer::make()
                ->usingModel($model)
                ->actingFor($user)
                ->countingTokensFor($countBudget ? $user : null)
                ->onChannel($channel)
                ->continuing($conversation)
                ->withTurn($turn)
                ->handle($prepared->prompt)
                ->usingProtocol($protocol)
                ->then(function (StreamedAgentResponse $response) use ($user, $channel, $protocol, $conversation, $lock, $queueSummary, $prepared, $turn): void {
                    $lock->release();

                    $answer = AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps, $channel, $turn->articles());

                    LogAnswer::make()->handle($user, $answer, $prepared->articles, $turn, $prepared->search);

                    $contextShare = ContextLimit::shareAfter($response);

                    $protocol->finishWith($answer->meta->is_complete, PrepareQuestion::tokensLeftToday($user), $contextShare, ContextLimit::isAlmostFull($contextShare), $answer->sources, $answer->no_answer);

                    if ($queueSummary) {
                        SummarizeConversationJob::dispatch($conversation->id);
                    }
                })
                ->catch(function (Throwable $exception) use ($user, $lock): void {
                    $lock->release();

                    Log::warning('A streamed answer failed after the stream started.', [
                        'user_id' => $user->id,
                        'exception' => $exception::class,
                    ]);
                });
        } catch (Throwable $exception) {
            $lock?->release();

            throw $exception;
        }
    }
}
