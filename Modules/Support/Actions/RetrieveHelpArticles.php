<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Users\Enums\Channel;

/**
 * Retrieves the help articles for one question, before the prompt (ADR 0034): the best articles for the reader, in
 * a count and a size that the prompt can hold. The model does not decide to search, and it does not write the
 * query: code searches with the text of the user, for each question.
 *
 * - The search is SearchHelpArticles, with the channel of the request. So the access rule of the search is the
 *   access rule of the prompt: an admin policy never enters the prompt of a rider, also when it is the nearest text.
 * - The limit is `support.articles.context.limit`, not the limit of a search page. Each article in the prompt costs
 *   tokens in each step of the turn. With a limit of 0, the retrieval is off, and no request is made.
 * - The block has a maximum of estimated tokens, `support.articles.context.max_tokens`. The articles go in whole,
 *   the nearest first. An article that does not fit is left out and counted, and the next article gets its chance.
 *   An article is never cut: half of a list of steps is a wrong instruction.
 * - A failed search does not stop the question. The assistant can still read trips and payments with its tools.
 *   The result has no article and the status Unavailable, and a warning is in the log.
 * - A text below the minimum length of a search, such as "ok", makes no request. The length is the length of the
 *   text as the search embeds it (SearchHelpArticles::normalize()), so a text of spaces that cannot be seen
 *   makes no request too.
 *
 * The estimate of the tokens is the estimate of the context limit (ContextEstimate), with the ratio of a text. It
 * is above the real count, so a block at the maximum is below it in real tokens.
 */
class RetrieveHelpArticles
{
    use AsFake,
        AsObject;

    public function handle(Channel $channel, string $text): RetrievedHelpArticlesData
    {
        $limit = self::limit();

        if ($limit === 0) {
            return RetrievedHelpArticlesData::without(RetrievalStatus::Off);
        }

        $text = trim($text);

        if (mb_strlen(SearchHelpArticles::normalize($text)) < (int) config('support.articles.search.min_question_length')) {
            return RetrievedHelpArticlesData::without(RetrievalStatus::Completed);
        }

        try {
            $found = SearchHelpArticles::make()->handle($channel, HelpArticleSearchData::fromArray(['question' => $text, 'limit' => $limit]));
        } catch (HelpArticleSearchUnavailableException $exception) {
            Log::warning('The retrieval of help articles failed. The question continues with no articles.', [
                'channel' => $channel->value,
                'exception' => ($exception->getPrevious() ?? $exception)::class,
            ]);

            return RetrievedHelpArticlesData::without(RetrievalStatus::Unavailable);
        }

        $articles = [];
        $tokens = 0;
        $notFit = 0;

        foreach ($found->articles as $article) {
            $size = self::estimatedTokens($article->article);

            if ($tokens + $size > self::maxTokens()) {
                $notFit++;

                continue;
            }

            $articles[] = $article;
            $tokens += $size;
        }

        return RetrievedHelpArticlesData::fromArray([
            'articles' => $articles,
            'not_fit' => $notFit,
            'estimated_tokens' => $tokens,
            'status' => RetrievalStatus::Completed,
        ]);
    }

    /**
     * The most articles of one block. 0: the retrieval is off.
     */
    public static function limit(): int
    {
        return max(0, (int) config('support.articles.context.limit'));
    }

    /**
     * The most estimated tokens of the articles of one block.
     */
    public static function maxTokens(): int
    {
        return (int) config('support.articles.context.max_tokens');
    }

    /**
     * The estimated tokens that the block of a question can have at most: the space that an estimate reserves
     * before the question is known (ContextLimit::estimateBeforeQuestion()). 0 when the retrieval is off.
     */
    public static function reservedTokens(): int
    {
        return self::limit() === 0 ? 0 : self::maxTokens();
    }

    /**
     * The estimated tokens of one article in the block, with its tags.
     */
    public static function estimatedTokens(HelpArticle $article): int
    {
        return ContextEstimate::tokens(new ContextSizes(userMessages: mb_strlen(HelpArticlesBlock::article($article))));
    }
}
