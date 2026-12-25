<?php

namespace Modules\Ai\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The embeddings of a list of texts, from one request, with what the request used and cost.
 */
class EmbeddedTextsData
{
    use AsDTO;

    /** @var list<list<float>> one vector for each text, in the sequence of the texts */
    public array $vectors;

    /** The embedding model that made the vectors. A vector is comparable only with a vector of the same model. */
    public string $model;

    /** The count of numbers in each vector. */
    public int $dimensions;

    /** The texts that went to the AI provider. Each other text has its vector from the cache. */
    public int $sent;

    /** The input tokens that the AI provider counted for the request. An embedding model has no output tokens. */
    public int $tokens;

    /** The cost of the request in USD, from the price table (Modules/Ai/config/prices.php). */
    public float $cost_usd;
}
