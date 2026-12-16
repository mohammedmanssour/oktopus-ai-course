<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AskedQuestionData;
use Modules\Support\Data\QuestionData;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Users\Models\User;

/**
 * Answers one question of a user, inside the daily token budget of that user.
 *
 * The agent runs for this user: its tools read the trips of this user and no other. A question about a trip
 * names the trip, and the action reads it from the trips of the user first, as TripsController::show() does:
 * a trip of another user and a missing trip give the same ModelNotFoundException, before the budget check and
 * before any request to the AI provider.
 *
 * An answer at the step limit of the agent is a warning in the log: a feature where many answers reach the limit
 * needs a better tool result, not a higher limit.
 *
 * A user at the budget gets TokenBudgetExceededException, and the model gets no request. A call that fails
 * records no usage. The check runs before the call and the count grows after it, so requests that run at
 * the same moment can pass the check together: the user can exceed the budget by one answer for each of them.
 */
class AskQuestion
{
    use AsFake,
        AsObject;

    public function handle(User $user, QuestionData $question): AskedQuestionData
    {
        $trip = $question->trip_id === null ? null : $user->trips()->findOrFail($question->trip_id);

        $budget = (int) config('support.questions.daily_token_budget');

        if (QuestionTokenUsage::usedToday($user) >= $budget) {
            throw new TokenBudgetExceededException;
        }

        $answer = AnswerQuestion::make()
            ->actingFor($user)
            ->handle(QuestionPrompt::for($question->question, $trip));

        RecordTokenUsage::make()->handle($user, $answer->meta);

        Log::info('The model answered a question.', ['user_id' => $user->id, ...$answer->meta->toArray()]);

        if ($answer->meta->reached_step_limit) {
            Log::warning('An answer reached the step limit of the agent.', [
                'user_id' => $user->id,
                'steps' => $answer->meta->steps,
                'tool_calls' => $answer->meta->tool_calls,
                'input_tokens' => $answer->meta->input_tokens,
            ]);
        }

        foreach ($answer->tool_calls as $toolCall) {
            Log::info('The model called a tool.', ['user_id' => $user->id, ...$toolCall->toArray()]);
        }

        return AskedQuestionData::fromArray([
            'answer' => $answer,
            'tokens_left_today' => max(0, $budget - QuestionTokenUsage::usedToday($user)),
        ]);
    }
}
