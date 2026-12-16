<?php

namespace Modules\Support\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AskedQuestionData;
use Modules\Support\Data\QuestionData;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Users\Models\User;

/**
 * Answers one question of a user, inside the daily token budget of that user, and returns the whole answer at
 * the end of the run. StreamQuestion gives the same answer in parts.
 *
 * PrepareQuestion runs the checks first: the trip of the user and the budget. A question that fails a check gets
 * no request to the AI provider. The agent runs for this user: its tools read the trips of this user and no other.
 *
 * A call that fails records no usage. The check runs before the call and the count grows after it, so requests
 * that run at the same moment can pass the check together: the user can exceed the budget by one answer for each
 * of them.
 */
class AskQuestion
{
    use AsFake,
        AsObject;

    public function handle(User $user, QuestionData $question): AskedQuestionData
    {
        $prompt = PrepareQuestion::make()->handle($user, $question);

        $answer = AnswerQuestion::make()->actingFor($user)->handle($prompt);

        RecordTokenUsage::make()->handle($user, $answer->meta);

        LogAnswer::make()->handle($user, $answer);

        return AskedQuestionData::fromArray([
            'answer' => $answer,
            'tokens_left_today' => max(0, PrepareQuestion::budget() - QuestionTokenUsage::usedToday($user)),
        ]);
    }
}
