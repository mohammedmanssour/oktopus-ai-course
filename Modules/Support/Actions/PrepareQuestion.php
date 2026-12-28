<?php

namespace Modules\Support\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Data\PreparedQuestionData;
use Modules\Support\Data\QuestionData;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * The checks that can refuse a question, and the prompt of a question that passed them. The direct answer
 * (AskQuestion) and the stream (StreamQuestion) both call it, so the two routes refuse the same questions.
 *
 * A question about a trip names the trip, and the action reads it from the trips of the user in the app of the
 * question, as CreateSupportRequest does: the trips that the user requested in the user app, the trips that the user
 * drove in the driver app. A trip of another user, a trip of the other role, and a missing trip give the same
 * ModelNotFoundException, before the budget check.
 *
 * A question can continue a conversation, which the caller read before (StreamQuestion: the 404 of an unknown
 * conversation and the lock come first). When the first step of the turn is above the context limit, the
 * conversation is full: ConversationFullException, a 409 with the code `conversation_full` (ContextLimit, ADR
 * 0022). The check runs after the trip check and before the budget check: a full conversation is a state of the
 * conversation, and a user at the budget must also learn it.
 *
 * The budget is one row for each user and day, for the two apps: a user who rides and drives has one budget. A user at the daily token budget gets TokenBudgetExceededException. In both cases the
 * model gets no request.
 *
 * A stream sends its status before the model answers, so a check that runs after the stream starts cannot give
 * a 404 or a 429. Each check that can refuse a question is here, and it runs before the stream starts.
 *
 * The prompt has the state of the user before this turn: the roles, the open trip, and the unpaid trip (ReadUserState,
 * ADR 0029). The action reads it again for each turn of a stored conversation, after the checks of the trip and
 * before the prompt, so the context limit measures the prompt that the model gets.
 *
 * The prompt also has the help articles of the question (RetrieveHelpArticles, ADR 0034). The retrieval runs after
 * the trip check: a question that the trip check refuses makes no request to the embedding provider. It runs before
 * the check of the context limit, so the limit counts the block. A user at the budget still makes one embedding
 * request for each refused question: it costs approximately 10 tokens, a repeated question reads the cache, and the
 * rate limit of the route bounds it. A failed search does not refuse the question: the prompt then says that no
 * article is available.
 *
 * The retrieval searches with the search question of the message (WriteSearchQuestion, ADR 0045): the words of the user,
 * or a text with the subject of the turns before. The prompt keeps the words of the user. A user at the budget causes no
 * request to the small model that can write it, and the refusals keep their sequence: a full conversation gives a 409
 * before the budget gives a 429. DivideQuestion can divide the search question of a message with two parts (ADR 0053), with
 * the same rule for a user at the budget. WriteHypotheticalAnswer can give the search a hypothetical answer (HyDE, ADR 0054).
 * That text is for the search only, and it is never in the prompt.
 *
 * A conversation script (RunConversationScript) asks its questions through the same checks, with two changes: the
 * moment of a turn comes from the script, and a run that uses no daily token budget skips the budget check.
 */
class PrepareQuestion
{
    use AsFake,
        AsObject;

    /**
     * @param  ?CarbonImmutable  $askedAt  the moment of the question; null for now, in the time zone of the user
     * @param  bool  $checkBudget  false for a run that uses no daily token budget, such as an eval
     *
     * @throws ModelNotFoundException when the trip is not a trip of the user
     * @throws ConversationFullException when the context of the turn is above the context limit
     * @throws TokenBudgetExceededException when the user used the daily token budget
     */
    public function handle(
        User $user,
        QuestionData $question,
        Channel $channel = Channel::UserApp,
        ?Conversation $conversation = null,
        ?CarbonImmutable $askedAt = null,
        bool $checkBudget = true,
    ): PreparedQuestionData {
        $trips = match ($channel) {
            Channel::UserApp => $user->trips(),
            Channel::DriverApp => $user->drivenTrips(),
            Channel::AdminPanel => throw new LogicException('The admin panel has no chat: an admin reads a trip in the admin panel.'),
        };

        $trip = $question->trip_id === null ? null : $trips->findOrFail($question->trip_id);

        $state = ReadUserState::make()->handle($user, $channel);

        $canAsk = ! $checkBudget || ! self::isAtBudget($user);
        $search = WriteSearchQuestion::make()->handle($question->question, $conversation->history ?? [], $canAsk);
        $search = DivideQuestion::make()->handle($search, $canAsk);
        $search = WriteHypotheticalAnswer::make()->handle($search, $channel, $canAsk);

        $articles = RetrieveHelpArticles::make()->forQuestion($channel, $search);

        $prompt = QuestionPrompt::for($question->question, $askedAt ?? $user->now(), $state, $trip, $channel, $articles);

        ContextLimit::check($user, $channel, $prompt, $conversation);

        if ($checkBudget) {
            self::checkBudget($user);
        }

        return PreparedQuestionData::fromArray(['prompt' => $prompt, 'articles' => $articles, 'search' => $search]);
    }

    /**
     * Refuses a user who used the daily token budget.
     *
     * @throws TokenBudgetExceededException
     */
    public static function checkBudget(User $user): void
    {
        if (self::isAtBudget($user)) {
            throw new TokenBudgetExceededException;
        }
    }

    /**
     * True when the user used the daily token budget.
     */
    private static function isAtBudget(User $user): bool
    {
        return QuestionTokenUsage::usedToday($user) >= self::budget();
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
