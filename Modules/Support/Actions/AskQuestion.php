<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AskedQuestionData;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Users\Models\User;

/**
 * Answers one question of a user, inside the daily token budget of that user.
 *
 * A user at the budget gets TokenBudgetExceededException, and the model gets no request. A call that fails
 * records no usage. The check runs before the call and the count grows after it, so requests that run at
 * the same moment can pass the check together: the user can exceed the budget by one answer for each of them.
 */
class AskQuestion
{
    use AsFake,
        AsObject;

    public function handle(User $user, string $question): AskedQuestionData
    {
        $budget = (int) config('support.questions.daily_token_budget');

        if (QuestionTokenUsage::usedToday($user) >= $budget) {
            throw new TokenBudgetExceededException;
        }

        $answer = AnswerQuestion::make()->handle(QuestionPrompt::for($question));

        RecordTokenUsage::make()->handle($user, $answer->meta);

        Log::info('The model answered a question.', ['user_id' => $user->id, ...$answer->meta->toArray()]);

        return AskedQuestionData::fromArray([
            'answer' => $answer,
            'tokens_left_today' => max(0, $budget - QuestionTokenUsage::usedToday($user)),
        ]);
    }
}
