<?php

namespace Modules\Support\Actions;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\AiException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Enums\HydeMode;
use Modules\Support\Prompts\HypotheticalAnswerPrompt;
use Modules\Users\Enums\Channel;

/**
 * Writes the hypothetical answer of a message (HyDE, ADR 0054). A short question does not look like the text of a help
 * article, and a hypothetical answer does. So its vector can be nearer to the correct chunk (SearchHelpArticleChunks).
 *
 * The step is off by default (`support.articles.hyde.mode`): it had no gain on the question set.
 *
 * The text is an invented rule of Oktopus. It goes to the embedding provider and nowhere else: it is not in the prompt, in
 * the log, or in a stored message. The eval `retrieval` stores it, because its questions are not from real users.
 *
 * The action runs after DivideQuestion. A divided message gets no hypothetical answer: each part is already one complete
 * question, and each one would need its own request to the small model.
 *
 * The action never stops a question. A timeout, an error of the AI provider, and an empty text give the search with the
 * question, with `hypothetical_answer_failed` and a warning. The warning has no text of the user.
 *
 * The request is a cost of Oktopus and uses no daily token budget, as the request of DivideQuestion. A user at the budget
 * must cause no request to a text model, so the caller gives `canAsk` false for that user.
 */
class WriteHypotheticalAnswer
{
    use AsFake,
        AsObject;

    /**
     * @param  bool  $canAsk  false when no request to a text model is permitted
     */
    public function handle(SearchQuestionData $search, Channel $channel, bool $canAsk = true): SearchQuestionData
    {
        if (! self::isOn() || ! $canAsk || ! $search->needs_help_articles || $search->parts !== [] || RetrieveHelpArticles::limit() === 0 || ! RetrieveHelpArticles::isLongEnough($search->text)) {
            return $search;
        }

        $started = hrtime(true);

        try {
            $response = (new HypotheticalAnswerAgent)->prompt(HypotheticalAnswerPrompt::for($search->text, $channel), model: (string) config('support.articles.hyde.model'));
        } catch (AiException|RequestException $exception) {
            return self::failed($search->withStepTime('hyde', $started), ['exception' => $exception::class]);
        }

        $search = $search->withStepTime('hyde', $started);
        $text = Str::squish($response->text);

        if ($text === '') {
            return self::failed($search, ['reason' => 'empty text']);
        }

        $written = clone $search;
        $written->hypothetical_answer = $text;
        $written->input_tokens += $response->usage->inputTokens;
        $written->output_tokens += $response->usage->outputTokens;

        return $written;
    }

    /**
     * True when a mode of HyDE is on.
     */
    public static function isOn(): bool
    {
        return HydeMode::configured() !== HydeMode::Off;
    }

    /**
     * @param  array<string, string>  $reason
     */
    private static function failed(SearchQuestionData $search, array $reason): SearchQuestionData
    {
        Log::warning('The small model wrote no hypothetical answer. The search uses the question.', $reason);

        $question = clone $search;
        $question->hypothetical_answer_failed = true;

        return $question;
    }
}
