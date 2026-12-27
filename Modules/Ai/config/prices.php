<?php

/*
 * The prices of the AI provider for the models that Oktopus uses, in USD for one million tokens, and the date the
 * price list was read. Prices change: read the price list of the AI provider before each release, and change the
 * date with the price.
 *
 * Each model has four prices (ADR 0025):
 * - input: an input token that the AI provider did not read from the prompt cache and did not write to it.
 * - output: a token that the model wrote.
 * - cache_read: an input token that the AI provider read from the prompt cache.
 * - cache_write: an input token that the AI provider wrote to the prompt cache, with the lifetime of 5 minutes.
 *   Oktopus uses no other lifetime (SupportAgent): a write with the lifetime of one hour has a different price.
 *
 * The share of a cache price in the input price is not the same for each model: a read of claude-sonnet-5-5 is
 * 0.05 of its input price, and a read of claude-haiku-5-5 is 0.1. So the table has the four prices, not one factor.
 *
 * A model that is not in this table has no price, not a price of zero. An eval refuses to run with it
 * (Modules\Ai\Support\Pricing).
 *
 * An embedding model has one price: an input token. It writes no text, so it has no output token and no prompt
 * cache (ADR 0031). VoyageAI gives each account its first 200 million tokens of voyage-4 free: the table holds the
 * list price, so a cost of Oktopus is the cost after the free tokens are used.
 *
 * A reranking model has one price too: an input token (ADR 0052). VoyageAI counts the tokens of the query one time for
 * each document, and the tokens of each document. The first 200 million tokens are free here too.
 */
return [
    'models' => [
        'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00, 'read_on' => '2026-12-20'],
        'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50, 'read_on' => '2026-12-20'],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125, 'read_on' => '2026-12-20'],
    ],
    'embedding_models' => [
        'voyage-4' => ['input' => 0.06, 'read_on' => '2026-12-22'],
    ],
    'reranking_models' => [
        'rerank-3' => ['input' => 0.05, 'read_on' => '2026-12-26'],
        'rerank-3-lite' => ['input' => 0.02, 'read_on' => '2026-12-26'],
    ],
];
