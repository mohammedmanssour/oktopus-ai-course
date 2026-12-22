<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The result of one run of EmbedHelpArticles: the slugs of the articles in each group, and what the requests cost.
 */
class EmbeddedHelpArticlesData
{
    use AsDTO;

    /** @var list<string> the articles that got a new vector */
    public array $embedded = [];

    /** @var list<string> the articles that changed or were deleted during the request: they got no vector */
    public array $changed = [];

    /** @var list<string> the articles above the maximum input of the embedding model: they were not sent */
    public array $too_long = [];

    /** The requests to the AI provider. */
    public int $requests = 0;

    /** The input tokens that the AI provider counted for all requests. */
    public int $tokens = 0;

    /** The cost of all requests in USD. */
    public float $cost_usd = 0.0;
}
