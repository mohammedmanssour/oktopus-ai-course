<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\FoundHelpArticleData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Data\HelpArticleSearchResultData;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Users\Enums\Channel;

/**
 * Finds the help articles that are nearest in meaning to a question, for a request of one channel (ADR 0033). The
 * result is a list of articles for a person: the search page of an app shows it.
 *
 * The vector search reads chunks, not articles (SearchHelpArticleChunks, ADR 0037). This action asks for some chunks
 * for each article of its limit (`support.articles.search.chunks_for_one_article`), and it keeps the best chunk of
 * each article. So an article has the place and the similarity of its best chunk, and it is in the result one time.
 * The access rule, the current vector, and the minimum similarity are the conditions of the chunk search.
 *
 * When one article has most of the near chunks, the result can have fewer articles than the limit. The reranker gives
 * `support.articles.rerank.candidates` chunks at most, for each limit (ADR 0052).
 *
 * - The question is normalized: lower case, and one space between words. So "How do I pay it?" and "how do i
 *   pay  it?" have one vector, and the second search reads it from the cache.
 * - When no chunk is near enough, the result is an empty list. It is a result, not an error.
 * - When the embedding provider fails, the articles come from the keyword search, with no similarity (ADR 0050).
 */
class SearchHelpArticles
{
    use AsFake,
        AsObject;

    /**
     * @throws HelpArticleSearchUnavailableException when the AI provider could not embed the question, and the keyword search found nothing
     */
    public function handle(Channel $channel, HelpArticleSearchData $search): HelpArticleSearchResultData
    {
        $limit = min($search->limit ?? (int) config('support.articles.search.default_limit'), (int) config('support.articles.search.max_limit'));

        $found = SearchHelpArticleChunks::make()->handle($channel, HelpArticleSearchData::fromArray([
            'question' => $search->question,
            'user_text' => $search->user_text,
            'limit' => $limit * (int) config('support.articles.search.chunks_for_one_article'),
            'min_similarity' => $search->min_similarity,
        ]));

        $articles = [];

        foreach ($found->chunks as $chunk) {
            $articles[$chunk->chunk->help_article_id] ??= FoundHelpArticleData::fromArray([
                'article' => $chunk->chunk->article,
                'chunk' => $chunk->chunk,
                'similarity' => $chunk->similarity,
                'score' => $chunk->score,
            ]);
        }

        return HelpArticleSearchResultData::fromArray([
            'articles' => array_slice(array_values($articles), 0, $limit),
            'origin' => $found->origin,
            'question' => $found->question,
            'min_similarity' => $found->min_similarity,
            'limit' => $limit,
            'tokens' => $found->tokens,
            'cost_usd' => $found->cost_usd,
            'reranked' => $found->reranked,
            'rerank_failed' => $found->rerank_failed,
            'rerank_tokens' => $found->rerank_tokens,
            'rerank_cost_usd' => $found->rerank_cost_usd,
        ]);
    }

    /**
     * The question as the search embeds it: lower case, with one space between words, and no space at the start
     * or at the end.
     */
    public static function normalize(string $question): string
    {
        return Str::of($question)->squish()->lower()->value();
    }
}
