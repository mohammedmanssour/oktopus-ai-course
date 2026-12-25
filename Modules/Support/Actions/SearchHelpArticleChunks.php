<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\HelpArticleChunkSearchResultData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;

/**
 * Finds the chunks of the help articles that are nearest in meaning to a question, for a request of one channel
 * (ADR 0037). It is the one vector search of the help articles: the search page of an app (SearchHelpArticles) and
 * the retrieval of a prompt (RetrieveHelpArticles) call it.
 *
 * - The question is normalized (SearchHelpArticles::normalize()), so two forms of one question have one vector, and
 *   the second search reads it from the cache.
 * - EmbedTexts makes the vector of the question, with the purpose Query. The query builder gets the vector, never
 *   the text: with a text, it would make its own request to the provider, with no input type and no limits.
 * - One SQL query reads the chunks: only the audiences of the channel, for the chunk and for its article (readableIn, ADR
 *   0047), only a vector of the current embedding model (searchable), and only a similarity at or above the minimum. A
 *   chunk of an admin policy is never in the result of the user app, also when it is the nearest chunk.
 * - The query does not read the vector column: a result has no vector. Each chunk has its article, for the slug and
 *   the title.
 * - When no chunk is near enough, the result is an empty list. It is a result, not an error.
 */
class SearchHelpArticleChunks
{
    use AsFake,
        AsObject;

    /**
     * @param  HelpArticleSearchData  $search  the question, the most chunks, and the lowest similarity
     *
     * @throws HelpArticleSearchUnavailableException when the AI provider could not embed the question
     */
    public function handle(Channel $channel, HelpArticleSearchData $search): HelpArticleChunkSearchResultData
    {
        $question = SearchHelpArticles::normalize($search->question);
        $maxChunks = (int) config('support.articles.search.max_chunks');
        $limit = max(1, min($search->limit ?? $maxChunks, $maxChunks));
        $minSimilarity = $search->min_similarity ?? (float) config('support.articles.search.min_similarity');

        try {
            $embedded = EmbedTexts::make()->handle([$question], EmbeddingPurpose::Query);
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            throw new HelpArticleSearchUnavailableException($exception);
        }

        return HelpArticleChunkSearchResultData::fromArray([
            'chunks' => $this->nearest($channel, $embedded->vectors[0], $minSimilarity, $limit)->all(),
            'question' => $question,
            'min_similarity' => $minSimilarity,
            'limit' => $limit,
            'tokens' => $embedded->tokens,
            'cost_usd' => $embedded->cost_usd,
        ]);
    }

    /**
     * The chunks that the channel can read, at or above the minimum similarity, the nearest first. The measurement of
     * a chunk size replaces this query with an index in memory (SearchChunksInMemory).
     *
     * @param  list<float>  $vector  the vector of the question
     * @return Collection<int, FoundHelpArticleChunkData>
     */
    protected function nearest(Channel $channel, array $vector, float $minSimilarity, int $limit): Collection
    {
        return HelpArticleChunk::query()
            ->readableIn($channel)
            ->searchable()
            ->with('article:id,slug,title,audience,body,updated_at')
            ->select(['id', 'help_article_id', 'position', 'content', 'audience', 'heading', 'anchor', 'section_position'])
            ->selectVectorDistance('embedding', $vector, 'distance')
            ->whereVectorSimilarTo('embedding', $vector, minSimilarity: $minSimilarity)
            ->limit($limit)
            ->get()
            ->toBase()
            ->map(fn (HelpArticleChunk $chunk): FoundHelpArticleChunkData => FoundHelpArticleChunkData::fromArray([
                'chunk' => $chunk,
                'similarity' => 1 - (float) $chunk->getAttribute('distance'),
            ]));
    }
}
