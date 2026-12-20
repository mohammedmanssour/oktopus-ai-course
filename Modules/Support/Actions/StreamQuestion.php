<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Data\AnswerData;
use Modules\Support\Data\QuestionData;
use Modules\Support\Streaming\SupportChatProtocol;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use Throwable;

/**
 * Answers one question of a user as a stream, inside the daily token budget of that user. It is the stream form
 * of AskQuestion: the same checks, the same agent, the same count of the tokens, and the same log lines. The channel
 * comes from the credential of the request: it selects the trips that the user can attach and the tool set.
 *
 * The order is the contract. PrepareQuestion runs before the stream exists: a trip of another user throws
 * ModelNotFoundException, a full conversation throws ConversationFullException, and a user at the budget throws
 * TokenBudgetExceededException, so the route answers 404, 409, or 429 and the model gets no request. After that, the route sends the status 200 and the stream starts. An
 * error of the AI provider after the start cannot change the status: it becomes a part of the stream.
 *
 * The action records no usage. The agent counts its tokens for this user, and RecordStepTokenUsage adds each step
 * to the budget when the step ends. A user who closes the stream ends the run before then(): the steps that ended
 * are in the budget, and the log has no line for the answer.
 *
 * After the last event of the run (then()), the action writes the log lines and gives the protocol the values of
 * the `finish` part: `isComplete`, `tokensLeftToday`, and the share of the context limit that the context uses
 * (ContextLimit, ADR 0022). The route has no stored conversation before Module 9, so the share is the share of this
 * one question. A run that fails after the start writes a warning with
 * the user and the class of the exception (catch()).
 */
class StreamQuestion
{
    use AsFake,
        AsObject;

    public function handle(User $user, QuestionData $question, Channel $channel = Channel::UserApp): StreamableAgentResponse
    {
        $prompt = PrepareQuestion::make()->handle($user, $question, $channel);

        $protocol = new SupportChatProtocol;

        return StreamAnswer::make()
            ->actingFor($user)
            ->countingTokensFor($user)
            ->onChannel($channel)
            ->handle($prompt)
            ->usingProtocol($protocol)
            ->then(function (StreamedAgentResponse $response) use ($user, $protocol): void {
                $answer = AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps);

                LogAnswer::make()->handle($user, $answer);

                $contextShare = ContextLimit::shareAfter($response);

                $protocol->finishWith($answer->meta->is_complete, PrepareQuestion::tokensLeftToday($user), $contextShare, ContextLimit::isAlmostFull($contextShare));
            })
            ->catch(function (Throwable $exception) use ($user): void {
                Log::warning('A streamed answer failed after the stream started.', [
                    'user_id' => $user->id,
                    'exception' => $exception::class,
                ]);
            });
    }
}
