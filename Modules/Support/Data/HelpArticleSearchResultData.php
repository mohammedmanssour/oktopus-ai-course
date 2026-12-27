<?php

namespace Modules\Support\Data;

use Modules\Support\Enums\ChunkSearchOrigin;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The result of a search of the help articles, with the values that the search used and what it cost.
 */
class HelpArticleSearchResultData
{
    use AsDTO;

    /** @var list<FoundHelpArticleData> the articles of the chunks, each one time, the best first */
    public array $articles = [];

    /** Which search found the articles: by meaning, or by keywords after a failure of the embedding provider. */
    public ChunkSearchOrigin $origin = ChunkSearchOrigin::Vector;

    /** The question as the search embedded it: lower case, with one space between words. */
    public string $question;

    /** The lowest similarity of a result in this search. The keyword search does not use it. */
    public float $min_similarity;

    /** The most articles of this search. */
    public int $limit;

    /**
     * The tokens of the embedding request: 0 when the vector of the question came from the cache. 0 is not a proof
     * of the cache: VoyageAI counted 0 tokens for the question "hello". The log line of LogEmbeddingRequests is the
     * record of a request.
     */
    public int $tokens = 0;

    /** The cost of the embedding request in USD: 0 when the vector of the question came from the cache. */
    public float $cost_usd = 0.0;

    /** True when the reranker set the order (ADR 0052). The minimum is then the minimum score, and not the minimum similarity. */
    public bool $reranked = false;

    /** True when the reranker was on and failed. The order is the order of the search. */
    public bool $rerank_failed = false;

    /** The tokens of the reranking, also when its scores came from the cache. */
    public int $rerank_tokens = 0;

    /** The cost of the reranking request in USD: 0 when its scores came from the cache. */
    public float $rerank_cost_usd = 0.0;
}
