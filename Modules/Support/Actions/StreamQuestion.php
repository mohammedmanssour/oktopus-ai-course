<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\AnswerData;
use Modules\Support\Data\QuestionData;
use Modules\Users\Models\User;
use Throwable;

/**
 * Answers one question of a user as a stream, inside the daily token budget of that user. It is the stream form
 * of AskQuestion: the same checks, the same agent, the same usage record, and the same log lines.
 *
 * The order is the contract. PrepareQuestion runs before the stream exists: a trip of another user throws
 * ModelNotFoundException, and a user at the budget throws TokenBudgetExceededException, so the route answers 404
 * or 429 and the model gets no request. After that, the route sends the status 200 and the stream starts. An
 * error of the AI provider after the start cannot change the status: it becomes a part of the stream.
 *
 * The usage is recorded, and the log lines are written, after the last event of the run (then()). A run that fails
 * after the start writes a warning with the user and the class of the exception (catch()), and records no usage.
 */
class StreamQuestion
{
    use AsFake,
        AsObject;

    public function handle(User $user, QuestionData $question): StreamableAgentResponse
    {
        $prompt = PrepareQuestion::make()->handle($user, $question);

        return StreamAnswer::make()
            ->actingFor($user)
            ->handle($prompt)
            ->then(function (StreamedAgentResponse $response) use ($user): void {
                $answer = AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps);

                RecordTokenUsage::make()->handle($user, $answer->meta);

                LogAnswer::make()->handle($user, $answer);
            })
            ->catch(function (Throwable $exception) use ($user): void {
                Log::warning('A streamed answer failed after the stream started.', [
                    'user_id' => $user->id,
                    'exception' => $exception::class,
                ]);
            });
    }
}
