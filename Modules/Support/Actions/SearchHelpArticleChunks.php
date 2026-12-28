<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Actions\RerankTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Exceptions\RerankingInputTooLargeException;
use Modules\Support\Data\ChunkData;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\HelpArticleChunkSearchResultData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Enums\ChunkSearchMode;
use Modules\Support\Enums\ChunkSearchOrigin;
use Modules\Support\Enums\HydeMode;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\HelpArticles\ExactTerms;
use Modules\Support\HelpArticles\RankFusion;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;

/**
 * Finds the chunks of the help articles that are nearest in meaning to a question, for a request of one channel
 * (ADR 0037). It is the one search of the help articles: the search page of an app (SearchHelpArticles) and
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
 * - When the embedding provider fails or is too slow, the keyword search reads the same table (ADR 0050,
 *   SearchHelpArticleChunksByKeyword). The result says it in `origin`, and one warning is in the log. When no chunk has a
 *   word of the question, the search fails: an empty list would say that no article exists.
 * - `support.articles.search.mode` can add the keyword search to a search that works (ChunkSearchMode, ADR 0051). RankFusion
 *   merges the two lists. The default is the vector search only, because each merge made the question set worse.
 * - With `support.articles.rerank.enabled`, the search has two stages (ADR 0052). The first stage collects candidates, with
 *   no minimum similarity. The reranker reads the question with each candidate and sets the order. A chunk below the
 *   minimum score goes out, and the limit comes last. The access rule is in the query of the first stage, so the
 *   reranker never gets a text that the channel cannot read.
 * - The reranker is optional. When it fails, the result is the search with no reranker, and one warning is in the log. It
 *   does not run for zero candidates or one, after a failure of the embedding provider (the two have one provider, and the
 *   user would wait for two timeouts), and for a search with its own minimum similarity (a measurement of the first stage).
 * - The parts of one message are searched together (forParts(), ADR 0053): one embedding request has each question, so a
 *   failed provider makes the user wait one time. Each part has its own reranking request, one after the other.
 * - A search can have a hypothetical answer (HyDE, ADR 0054). HydeMode selects the vectors of the first stage: the question,
 *   the hypothetical answer, or the two. It changes only which chunks are candidates. The reranker, the keyword search, and
 *   the exact terms read the question, so a score still compares with the minimum score.
 */
class SearchHelpArticleChunks
{
    use AsFake,
        AsObject;

    /**
     * @param  HelpArticleSearchData  $search  the question, the most chunks, and the lowest similarity
     *
     * @throws HelpArticleSearchUnavailableException when the AI provider could not embed the question, and the keyword search found nothing
     */
    public function handle(Channel $channel, HelpArticleSearchData $search): HelpArticleChunkSearchResultData
    {
        return $this->search($channel, $search, $this->embed([$search])[0]);
    }

    /**
     * One search for each part of a message, in the same sequence. A search that failed is null, so one part that fails does
     * not remove the chunks of the others.
     *
     * @param  non-empty-list<HelpArticleSearchData>  $searches
     * @return list<?HelpArticleChunkSearchResultData>
     */
    public function forParts(Channel $channel, array $searches): array
    {
        $embedded = $this->embed($searches);

        return array_map(function (HelpArticleSearchData $search, array|AiProviderUnavailableException|AiProviderTimeoutException $vector) use ($channel): ?HelpArticleChunkSearchResultData {
            try {
                return $this->search($channel, $search, $vector);
            } catch (HelpArticleSearchUnavailableException) {
                return null;
            }
        }, $searches, $embedded);
    }

    /**
     * The vectors of each search, from one request: the question, the hypothetical answer, or the two (HydeMode). The first
     * search has the tokens and the cost of the request. A failure of the provider is a value and not an exception, because the
     * keyword search can still answer.
     *
     * A hypothetical answer has the purpose Query too, although it has the form of a document. The purpose Document has a
     * timeout of 30 seconds, for a job on the queue, and here a user waits. In the 20 candidates of the reranker, the two
     * purposes found the same number of passages (ADR 0054). Without the reranker, Document is better: measure again then.
     *
     * @param  non-empty-list<HelpArticleSearchData>  $searches
     * @return non-empty-list<array{vectors: non-empty-list<list<float>>, tokens: int, cost_usd: float}|AiProviderUnavailableException|AiProviderTimeoutException>
     */
    private function embed(array $searches): array
    {
        $texts = array_map(self::textsToEmbed(...), $searches);

        try {
            $embedded = EmbedTexts::make()->handle(array_merge(...$texts), EmbeddingPurpose::Query);
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            return array_fill(0, count($searches), $exception);
        }

        $results = [];
        $next = 0;

        foreach ($texts as $index => $ofSearch) {
            $results[] = [
                'vectors' => array_map(fn (int $offset): array => $embedded->vectors[$next + $offset], array_keys($ofSearch)),
                'tokens' => $index === 0 ? $embedded->tokens : 0,
                'cost_usd' => $index === 0 ? $embedded->cost_usd : 0.0,
            ];
            $next += count($ofSearch);
        }

        return $results;
    }

    /**
     * The texts whose vectors the first stage uses. The question is normalized, so its vector comes from the cache the second
     * time. A hypothetical answer is new each time, and it keeps its capital letters, as the text of a chunk does.
     *
     * @return non-empty-list<string>
     */
    private static function textsToEmbed(HelpArticleSearchData $search): array
    {
        $question = SearchHelpArticles::normalize($search->question);

        return $search->hypothetical_answer === null ? [$question] : match (HydeMode::configured()) {
            HydeMode::Off => [$question],
            HydeMode::Replace => [$search->hypothetical_answer],
            HydeMode::Add => [$question, $search->hypothetical_answer],
        };
    }

    /**
     * @param  array{vectors: non-empty-list<list<float>>, tokens: int, cost_usd: float}|AiProviderUnavailableException|AiProviderTimeoutException  $embedded
     *
     * @throws HelpArticleSearchUnavailableException when the AI provider could not embed the question, and the keyword search found nothing
     */
    private function search(Channel $channel, HelpArticleSearchData $search, array|AiProviderUnavailableException|AiProviderTimeoutException $embedded): HelpArticleChunkSearchResultData
    {
        $question = SearchHelpArticles::normalize($search->question);
        $maxChunks = (int) config('support.articles.search.max_chunks');
        $limit = max(1, min($search->limit ?? $maxChunks, $maxChunks));
        $minSimilarity = $search->min_similarity ?? (float) config('support.articles.search.min_similarity');

        if (! is_array($embedded)) {
            return HelpArticleChunkSearchResultData::fromArray([
                'chunks' => $this->byKeyword($channel, $question, $limit, $embedded)->all(),
                'origin' => ChunkSearchOrigin::Keyword,
                'question' => $question,
                'min_similarity' => $minSimilarity,
                'limit' => $limit,
            ]);
        }

        $vectors = $embedded['vectors'];
        $matching = $this->matching($channel, $search->user_text ?? $search->question, $question, $vectors[0]);
        $reranked = $search->min_similarity === null && self::reranks()
            ? $this->reranked($channel, $search->question, $this->firstStage($channel, $vectors, $matching, 0.0, self::rerankCandidates()), $limit)
            : [];

        return HelpArticleChunkSearchResultData::fromArray([
            'chunks' => isset($reranked['chunks']) ? [] : $this->firstStage($channel, $vectors, $matching, $minSimilarity, $limit)->all(),
            'origin' => $matching->isEmpty() ? ChunkSearchOrigin::Vector : ChunkSearchOrigin::Hybrid,
            'question' => $question,
            'min_similarity' => $minSimilarity,
            'limit' => $limit,
            'tokens' => $embedded['tokens'],
            'cost_usd' => $embedded['cost_usd'],
            ...$reranked,
        ]);
    }

    /**
     * The search with no reranker: the vector list, or the merge of the two lists in a hybrid mode.
     *
     * @param  non-empty-list<list<float>>  $vectors
     * @param  Collection<int, FoundHelpArticleChunkData>  $matching  the keyword list; empty for a vector search
     * @return Collection<int, FoundHelpArticleChunkData>
     */
    private function firstStage(Channel $channel, array $vectors, Collection $matching, float $minSimilarity, int $limit): Collection
    {
        return $matching->isEmpty()
            ? $this->nearestToEach($channel, $vectors, $minSimilarity, $limit)
            : $this->merged($this->nearestToEach($channel, $vectors, $minSimilarity, self::candidates()), $matching, $limit);
    }

    /**
     * The vector list. With the vectors of the question and of its hypothetical answer (HydeMode::Add), it is the merge of
     * two lists with RankFusion: the two searches are for one question, so a chunk in the two lists has more evidence.
     *
     * @param  non-empty-list<list<float>>  $vectors
     * @return Collection<int, FoundHelpArticleChunkData>
     */
    private function nearestToEach(Channel $channel, array $vectors, float $minSimilarity, int $limit): Collection
    {
        $lists = array_map(fn (array $vector): Collection => $this->nearest($channel, $vector, $minSimilarity, $limit), $vectors);

        return count($lists) === 1 ? $lists[0] : $this->merged($lists[0], $lists[1], $limit, 1.0);
    }

    /**
     * The second stage: the candidates in the order of the reranker, at or above the minimum score. The reranker reads the
     * text that the embedding model read: the context header and the content (ADR 0039). It gets the question with its
     * capital letters, because they can help a model that reads.
     *
     * The result has no key `chunks` when the reranker did not set the order: it failed, or it had nothing to order. The log
     * line of a failure has no text of the user.
     *
     * @param  Collection<int, FoundHelpArticleChunkData>  $candidates
     * @return array{chunks?: list<FoundHelpArticleChunkData>, reranked?: true, rerank_failed?: true, rerank_tokens?: int, rerank_cost_usd?: float}
     */
    private function reranked(Channel $channel, string $question, Collection $candidates, int $limit): array
    {
        $candidates = array_values($candidates->all());

        if (count($candidates) < 2) {
            return [];
        }

        try {
            $reranked = RerankTexts::make()->handle(
                Str::squish($question),
                array_map(fn (FoundHelpArticleChunkData $found): string => self::textOf($found->chunk), $candidates),
                (int) config('support.articles.rerank.timeout'),
            );
        } catch (AiProviderUnavailableException|AiProviderTimeoutException|RerankingInputTooLargeException $exception) {
            Log::warning('The reranker failed. The help articles have the order of the search.', [
                'channel' => $channel->value,
                'exception' => $exception::class,
                'candidates' => count($candidates),
            ]);

            return ['rerank_failed' => true];
        }

        $minScore = (float) config('support.articles.rerank.min_score');
        $chunks = [];

        foreach ($reranked->scores as $index => $score) {
            if ($score < $minScore || count($chunks) === $limit) {
                break;
            }

            $chunks[] = FoundHelpArticleChunkData::fromArray([
                'chunk' => $candidates[$index]->chunk,
                'similarity' => $candidates[$index]->similarity,
                'score' => $score,
            ]);
        }

        return ['chunks' => $chunks, 'reranked' => true, 'rerank_tokens' => $reranked->tokens, 'rerank_cost_usd' => $reranked->cost_usd];
    }

    private static function textOf(HelpArticleChunk $chunk): string
    {
        return ChunkData::fromArray(['position' => $chunk->position, 'content' => $chunk->content, 'heading' => $chunk->heading])->textToEmbed($chunk->article->title);
    }

    private static function reranks(): bool
    {
        return (bool) config('support.articles.rerank.enabled');
    }

    /**
     * The chunks that the first stage gives to the reranker.
     */
    public static function rerankCandidates(): int
    {
        return max(1, min((int) config('support.articles.rerank.candidates'), (int) config('support.articles.search.max_chunks')));
    }

    /**
     * The second list of a hybrid search, by the mode. It is empty in the mode `vector`, for a question with no exact term
     * in the mode `hybrid_exact`, and when no chunk matches. The vector search is then the complete search.
     *
     * @param  string  $userText  the words of the user, for the exact terms
     * @param  list<float>  $vector
     * @return Collection<int, FoundHelpArticleChunkData>
     */
    private function matching(Channel $channel, string $userText, string $question, array $vector): Collection
    {
        return match ($this->mode()) {
            ChunkSearchMode::Vector => new Collection,
            ChunkSearchMode::HybridAll => SearchHelpArticleChunksByKeyword::make()->handle($channel, $question, self::candidates(), $vector),
            ChunkSearchMode::HybridExact => ($terms = ExactTerms::in($userText)) === []
                ? new Collection
                : SearchHelpArticleChunksByKeyword::make()->forExactTerms($channel, $terms, self::candidates(), $vector),
        };
    }

    /**
     * One list from the two lists, the best first. A chunk of the keyword list can have a similarity below the minimum:
     * the word is its evidence. The limit comes after the merge, so the order does not change with the limit.
     *
     * The merge of the two vector lists of HydeMode::Add uses it too, with an equal weight. A chunk in the two lists then has
     * the similarity of the second list.
     *
     * @param  Collection<int, FoundHelpArticleChunkData>  $nearest
     * @param  Collection<int, FoundHelpArticleChunkData>  $matching
     * @return Collection<int, FoundHelpArticleChunkData>
     */
    private function merged(Collection $nearest, Collection $matching, int $limit, ?float $weight = null): Collection
    {
        $id = fn (FoundHelpArticleChunkData $found): int => $found->chunk->id;
        $chunks = $matching->keyBy($id)->union($nearest->keyBy($id));
        $points = RankFusion::merge(
            [$nearest->map($id)->values()->all(), $matching->map($id)->values()->all()],
            [1.0, $weight ?? (float) config('support.articles.search.hybrid.keyword_weight')],
        );

        return collect(array_keys($points))->take($limit)->map(fn (int $id): FoundHelpArticleChunkData => $chunks[$id]);
    }

    /**
     * The chunks that each of the two searches gives to the merge.
     */
    private static function candidates(): int
    {
        return max(1, (int) config('support.articles.search.hybrid.candidates'));
    }

    /**
     * The measurement of a chunk size always uses the vector search (SearchChunksInMemory): its chunks are in no table, so
     * they have no full-text index.
     */
    protected function mode(): ChunkSearchMode
    {
        return ChunkSearchMode::configured();
    }

    /**
     * The chunks of the keyword search, after a failure of the embedding provider. The log line has no text of the user.
     *
     * @return Collection<int, FoundHelpArticleChunkData>
     *
     * @throws HelpArticleSearchUnavailableException when no chunk has a word of the question
     */
    private function byKeyword(Channel $channel, string $question, int $limit, AiProviderUnavailableException|AiProviderTimeoutException $failure): Collection
    {
        $chunks = SearchHelpArticleChunksByKeyword::make()->handle($channel, $question, $limit);

        if ($chunks->isEmpty()) {
            throw new HelpArticleSearchUnavailableException($failure);
        }

        Log::warning('The embedding provider failed. The help articles were searched by keywords only.', [
            'channel' => $channel->value,
            'exception' => $failure::class,
            'chunks' => $chunks->count(),
        ]);

        return $chunks;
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
