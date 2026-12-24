<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The result of a search of the chunks of the help articles, with the values that the search used and what it cost.
 */
class HelpArticleChunkSearchResultData
{
    use AsDTO;

    /** @var list<FoundHelpArticleChunkData> the chunks at or above the minimum similarity, the nearest first */
    public array $chunks = [];

    /** The question as the search embedded it: lower case, with one space between words. */
    public string $question;

    /** The lowest similarity of a result in this search. */
    public float $min_similarity;

    /** The most chunks of this search. */
    public int $limit;

    /** The tokens of the embedding request: 0 when the vector of the question came from the cache. */
    public int $tokens = 0;

    /** The cost of the embedding request in USD: 0 when the vector of the question came from the cache. */
    public float $cost_usd = 0.0;
}
