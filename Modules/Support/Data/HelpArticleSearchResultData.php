<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The result of a search of the help articles, with the values that the search used and what it cost.
 */
class HelpArticleSearchResultData
{
    use AsDTO;

    /** @var list<FoundHelpArticleData> the articles at or above the minimum similarity, the nearest first */
    public array $articles = [];

    /** The question as the search embedded it: lower case, with one space between words. */
    public string $question;

    /** The lowest similarity of a result in this search. */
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
}
