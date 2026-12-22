<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Data\FoundHelpArticleData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Data\HelpArticleSearchResultData;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\Models\HelpArticle;
use Modules\Users\Enums\Channel;

/**
 * Finds the help articles that are nearest in meaning to a question, for a request of one channel (ADR 0033).
 *
 * - The question is normalized: lower case, and one space between words. So "How do I pay it?" and "how do i
 *   pay  it?" have one vector, and the second search reads it from the cache.
 * - EmbedTexts makes the vector of the question, with the purpose Query. The query builder gets the vector, never
 *   the text: with a text, it would make its own request to the provider, with no input type and no limits.
 * - One SQL query reads the articles: only the audiences of the channel (readableIn), only an article with a
 *   current vector (searchable), and only a similarity at or above the minimum. An admin policy is never in the
 *   result of the user app, also when it is the nearest article.
 * - The query does not read the vector column: a result has no vector.
 * - When no article is near enough, the result is an empty list. It is a result, not an error.
 */
class SearchHelpArticles
{
    use AsFake,
        AsObject;

    /**
     * @throws HelpArticleSearchUnavailableException when the AI provider could not embed the question
     */
    public function handle(Channel $channel, HelpArticleSearchData $search): HelpArticleSearchResultData
    {
        $question = self::normalize($search->question);
        $limit = min($search->limit ?? (int) config('support.articles.search.default_limit'), (int) config('support.articles.search.max_limit'));
        $minSimilarity = $search->min_similarity ?? (float) config('support.articles.search.min_similarity');

        try {
            $embedded = EmbedTexts::make()->handle([$question], EmbeddingPurpose::Query);
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            throw new HelpArticleSearchUnavailableException($exception);
        }

        $vector = $embedded->vectors[0];

        $articles = HelpArticle::query()
            ->readableIn($channel)
            ->searchable()
            ->select(['id', 'slug', 'title', 'audience', 'body', 'updated_at'])
            ->selectVectorDistance('embedding', $vector, 'distance')
            ->whereVectorSimilarTo('embedding', $vector, minSimilarity: $minSimilarity)
            ->limit($limit)
            ->get();

        return HelpArticleSearchResultData::fromArray([
            'articles' => $articles->map(fn (HelpArticle $article): FoundHelpArticleData => FoundHelpArticleData::fromArray([
                'article' => $article,
                'similarity' => 1 - (float) $article->getAttribute('distance'),
            ]))->values()->all(),
            'question' => $question,
            'min_similarity' => $minSimilarity,
            'limit' => $limit,
            'tokens' => $embedded->tokens,
            'cost_usd' => $embedded->cost_usd,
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
