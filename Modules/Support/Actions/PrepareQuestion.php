<?php

namespace Modules\Support\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\QuestionData;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Users\Models\User;

/**
 * The checks that can refuse a question, and the prompt of a question that passed them. The direct answer
 * (AskQuestion) and the stream (StreamQuestion) both call it, so the two routes refuse the same questions.
 *
 * A question about a trip names the trip, and the action reads it from the trips of the user first, as
 * TripsController::show() does: a trip of another user and a missing trip give the same ModelNotFoundException,
 * before the budget check. A user at the daily token budget gets TokenBudgetExceededException. In both cases the
 * model gets no request.
 *
 * A stream sends its status before the model answers, so a check that runs after the stream starts cannot give
 * a 404 or a 429. Each check that can refuse a question is here, and it runs before the stream starts.
 */
class PrepareQuestion
{
    use AsFake,
        AsObject;

    /**
     * @throws ModelNotFoundException when the trip is not a trip of the user
     * @throws TokenBudgetExceededException when the user used the daily token budget
     */
    public function handle(User $user, QuestionData $question): string
    {
        $trip = $question->trip_id === null ? null : $user->trips()->findOrFail($question->trip_id);

        if (QuestionTokenUsage::usedToday($user) >= self::budget()) {
            throw new TokenBudgetExceededException;
        }

        return QuestionPrompt::for($question->question, $user->now(), $trip);
    }

    /**
     * What is left of the daily token budget of the user, and never below zero: the last answer can go above the
     * budget.
     */
    public static function tokensLeftToday(User $user): int
    {
        return max(0, self::budget() - QuestionTokenUsage::usedToday($user));
    }

    /**
     * The tokens that one user may use in one day for questions.
     */
    public static function budget(): int
    {
        return (int) config('support.questions.daily_token_budget');
    }
}
