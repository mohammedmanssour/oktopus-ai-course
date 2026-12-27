<?php

namespace Modules\Ai\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The scores of a list of texts for one query, from one reranking request or from the cache.
 */
class RerankedTextsData
{
    use AsDTO;

    /**
     * @var array<int, float> the score of each text by its index in the list of the caller, the best first. It has each
     *                        index one time. Compare a score only with a score of the same model.
     */
    public array $scores;

    /** The reranking model that made the scores. */
    public string $model;

    /** True when the scores came from the cache: there was no request, and the cost is 0. */
    public bool $from_cache;

    /** The tokens that the AI provider counted for the request. For scores from the cache: the tokens of the first request. */
    public int $tokens;

    /** What this call cost in USD, from the price table (Modules/Ai/config/prices.php). */
    public float $cost_usd;
}
