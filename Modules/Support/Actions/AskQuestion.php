<?php

namespace Modules\Support\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AskedQuestionData;
use Modules\Support\Data\QuestionData;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Users\Models\User;

/**
 * Answers one question of a user, inside the daily token budget of that user, and returns the whole answer at
 * the end of the run. StreamQuestion gives the same answer in parts.
 *
 * PrepareQuestion runs the checks first: the trip of the user and the budget. A question that fails a check gets
 * no request to the AI provider. It also retrieves the help articles of the question, and the prompt holds them.
 * The answer shows a source only from these articles and from the articles that a search of the model found (ADR
 * 0041 and ADR 0042).
 * The agent runs for this user: its tools read the trips of this user and no other.
 *
 * The action records no usage: the agent counts its tokens for this user, and RecordStepTokenUsage adds each step
 * to the budget when the step ends. So a call that fails on a later step keeps the steps that ended. The check
 * runs before the call and the count grows during it, so requests that run at the same moment can pass the check
 * together: the user can exceed the budget by one answer for each of them.
 */
class AskQuestion
{
    use AsFake,
        AsObject;

    public function handle(User $user, QuestionData $question): AskedQuestionData
    {
        $prepared = PrepareQuestion::make()->handle($user, $question);

        $turn = TurnChunks::ofRetrieved($prepared->articles);

        $answer = AnswerQuestion::make()
            ->actingFor($user)
            ->countingTokensFor($user)
            ->withTurn($turn)
            ->handle($prepared->prompt);

        LogAnswer::make()->handle($user, $answer, $prepared->articles, $turn, $prepared->search);

        return AskedQuestionData::fromArray([
            'answer' => $answer,
            'tokens_left_today' => PrepareQuestion::tokensLeftToday($user),
        ]);
    }
}
