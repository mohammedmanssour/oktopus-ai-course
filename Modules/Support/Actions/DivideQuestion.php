<?php

namespace Modules\Support\Actions;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Exceptions\AiException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SubQuestionAgent;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\HelpArticles\PartSigns;
use Modules\Support\Prompts\SubQuestionPrompt;

/**
 * Divides the search question of a message into its sub-questions (ADR 0053). The vector of a message with two subjects is
 * between the two, so one search can find one part and miss the other. RetrieveHelpArticles makes one search for each part.
 *
 * The step is off by default (`support.articles.sub_questions`): the search tool and one line in its instructions correct
 * as many answers, and the step makes a user wait. With the retrieval mode `block`, the assistant has no search tool, and the
 * step is the only way to find a missing part.
 *
 * With `sub_questions.only_with_signs`, the small model gets only a message with a sign of two parts (PartSigns, ADR 0056). A
 * message with no sign makes no request and does not wait.
 *
 * The action runs after WriteSearchQuestion, so a follow-up question already has its subject when the mode `written` is on.
 * The user then waits for two small models, one after the other.
 *
 * It returns the same search question, with the key `parts` when the message has two parts or three. For one part, the search
 * uses the text that it had: the small model does not change the words of a message with one subject.
 *
 * The prompt keeps the words of the user. Only a part with no chunk has its text in the prompt, in one line of the block
 * (HelpArticlesBlock). The parts select no audience: the channel does.
 *
 * The action never stops a question. A timeout, an error of the AI provider, a result that is not valid, and two equal parts
 * give the complete message, with `division_failed` and a warning. The warning has no text of the user.
 *
 * The request is a cost of Oktopus and uses no daily token budget, as the request of WriteSearchQuestion. A user at the
 * budget must cause no request to a text model, so the caller gives `canAsk` false for that user.
 */
class DivideQuestion
{
    use AsFake,
        AsObject;

    /**
     * @param  bool  $canAsk  false when no request to a text model is permitted
     */
    public function handle(SearchQuestionData $search, bool $canAsk = true): SearchQuestionData
    {
        if (! self::isOn() || ! $canAsk || ! $search->needs_help_articles || RetrieveHelpArticles::limit() === 0 || ! RetrieveHelpArticles::isLongEnough($search->text) || ! self::canHaveParts($search->text)) {
            return $search;
        }

        $agent = new SubQuestionAgent;
        $started = hrtime(true);

        try {
            $response = $agent->prompt(SubQuestionPrompt::for($search->text), model: (string) config('support.articles.sub_questions.model'));
        } catch (AiException|RequestException $exception) {
            return self::failed($search->withStepTime('division', $started), ['exception' => $exception::class]);
        }

        $search = $search->withStepTime('division', $started);
        $validator = Validator::make($response->toArray(), $agent->validationRules());

        if ($validator->fails()) {
            return self::failed($search, ['fields' => array_keys($validator->failed())]);
        }

        /** @var array{questions: list<string>} $result */
        $result = $validator->validated();
        $parts = array_map(trim(...), $result['questions']);

        if (count(array_unique(array_map(SearchHelpArticles::normalize(...), $parts))) !== count($parts)) {
            return self::failed($search, ['reason' => 'two equal parts']);
        }

        $divided = clone $search;
        $divided->parts = count($parts) > 1 ? $parts : [];
        $divided->input_tokens += $response->usage->inputTokens;
        $divided->output_tokens += $response->usage->outputTokens;

        return $divided;
    }

    /**
     * True when the sub-question step is on.
     */
    public static function isOn(): bool
    {
        return (bool) config('support.articles.sub_questions.enabled');
    }

    /**
     * False for a message that the step skips, because it has no sign of two parts.
     */
    private static function canHaveParts(string $text): bool
    {
        return ! config('support.articles.sub_questions.only_with_signs') || PartSigns::in($text);
    }

    /**
     * @param  array<string, mixed>  $reason
     */
    private static function failed(SearchQuestionData $search, array $reason): SearchQuestionData
    {
        Log::warning('The small model did not divide the message. The search uses the complete message.', $reason);

        $complete = clone $search;
        $complete->division_failed = true;

        return $complete;
    }
}
