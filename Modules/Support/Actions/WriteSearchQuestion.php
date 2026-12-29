<?php

namespace Modules\Support\Actions;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Messages\Message;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\Turns;
use Modules\Support\Agents\SearchQuestionAgent;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Enums\SearchQuestionMode;
use Modules\Support\Enums\SearchQuestionOrigin;
use Modules\Support\Prompts\SearchQuestionPrompt;

/**
 * Makes the search question of a message (ADR 0045): the text with which code searches the help articles before the
 * prompt (RetrieveHelpArticles). A follow-up question such as "And if I do it?" has a meaning only with the turn before
 * it. The model has the history, and the search does not.
 *
 * `support.conversations.search_question.mode` selects the way (SearchQuestionMode):
 * - `own`: the words of the user.
 * - `joined`: the question of the turn before, and the words of the user.
 * - `written`: SearchQuestionAgent writes one complete question.
 *
 * Code decides if a message needs another text than its own words, with no model:
 * - The retrieval is on, and the message is long enough for a search.
 * - A turn is before it. For the mode `written`, a message whose letters are mostly not Latin also gets a written
 *   question: the help articles are in English.
 *
 * The result is for the search only. The prompt keeps the words of the user, so an error of the small model gives wrong
 * articles, and never a changed question. The channel still selects the audience of the search, not this text.
 *
 * The action never stops a question. A timeout, an error of the AI provider, and a result that is not valid give the
 * words of the user, with the origin Failed and a warning. The warning has no text of the conversation.
 *
 * The request is a cost of Oktopus, as the conversation summary is: it uses no daily token budget. A user at the budget
 * must cause no request to a text model, so the caller gives `canAsk` false for that user.
 */
class WriteSearchQuestion
{
    use AsFake,
        AsObject;

    /**
     * @param  array<int, Message>  $history  the stored messages of the turns before the message; empty for a first message
     * @param  bool  $canAsk  false when no request to a text model is permitted
     */
    public function handle(string $question, array $history = [], bool $canAsk = true): SearchQuestionData
    {
        $turns = Turns::of($history);
        $mode = SearchQuestionMode::configured();

        if ($mode === SearchQuestionMode::Own || RetrieveHelpArticles::limit() === 0 || ! RetrieveHelpArticles::isLongEnough($question)) {
            return SearchQuestionData::own($question);
        }

        if ($mode === SearchQuestionMode::Joined) {
            return $turns === [] ? SearchQuestionData::own($question) : SearchQuestionData::fromArray([
                'text' => SearchQuestionPrompt::questionOf($turns[count($turns) - 1])."\n".$question,
                'origin' => SearchQuestionOrigin::Joined,
            ]);
        }

        if (! $canAsk || ($turns === [] && ! self::isMostlyNotLatin($question))) {
            return SearchQuestionData::own($question);
        }

        return $this->write($question, array_slice($turns, -self::earlierTurns()));
    }

    /**
     * True when more than half of the letters of the text are not Latin letters. A text with no letter gives false.
     */
    public static function isMostlyNotLatin(string $text): bool
    {
        return (int) preg_match_all('/(?!\p{Latin})\p{L}/u', $text) > (int) preg_match_all('/\p{Latin}/u', $text);
    }

    /**
     * The most turns before the message that the small model reads.
     */
    public static function earlierTurns(): int
    {
        return max(1, (int) config('support.conversations.search_question.earlier_turns'));
    }

    /**
     * @param  list<list<Message>>  $turns
     */
    private function write(string $question, array $turns): SearchQuestionData
    {
        $agent = new SearchQuestionAgent;
        $started = hrtime(true);

        try {
            $response = $agent->prompt(SearchQuestionPrompt::for($question, $turns), model: (string) config('support.conversations.search_question.model'));
        } catch (AiException|RequestException $exception) {
            return self::failed($question, ['exception' => $exception::class])->withStepTime('search_question', $started);
        }

        $validator = Validator::make($response->toArray(), $agent->validationRules());

        if ($validator->fails()) {
            return self::failed($question, ['fields' => array_keys($validator->failed())])->withStepTime('search_question', $started);
        }

        /** @var array{question: string, needs_help_articles: bool} $result */
        $result = $validator->validated();

        return SearchQuestionData::fromArray([
            'text' => trim($result['question']),
            'user_text' => $question,
            'origin' => SearchQuestionOrigin::Written,
            'needs_help_articles' => $result['needs_help_articles'],
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
        ])->withStepTime('search_question', $started);
    }

    /**
     * @param  array<string, mixed>  $reason
     */
    private static function failed(string $question, array $reason): SearchQuestionData
    {
        Log::warning('The model wrote no search question that is valid. The search uses the words of the user.', $reason);

        return SearchQuestionData::own($question, SearchQuestionOrigin::Failed);
    }
}
