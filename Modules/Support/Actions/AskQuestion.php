<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AnswerData;
use Modules\Users\Models\User;

/**
 * Answers one question of a user, and logs who used how many tokens.
 *
 * The log line has the user and the usage. It never has the question: a question can hold personal data.
 * A call that fails writes no log line here: the exception of the AI provider goes to the caller.
 */
class AskQuestion
{
    use AsFake,
        AsObject;

    public function handle(User $user, string $question): AnswerData
    {
        $answer = AnswerQuestion::make()->handle($question);

        Log::info('The model answered a question.', ['user_id' => $user->id, ...$answer->meta->toArray()]);

        return $answer;
    }
}
