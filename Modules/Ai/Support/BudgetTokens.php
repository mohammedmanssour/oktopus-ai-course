<?php

namespace Modules\Ai\Support;

use Laravel\Ai\Responses\Data\TextUsage;

/**
 * The input tokens of one step, as the daily token budget of a user counts them: each token at its price, as a
 * share of the price of an input token (ADR 0025).
 *
 * The budget is a count of tokens (Module 1), and a token was one price. With the prompt cache, an input token has
 * three prices: a token read from the cache costs 0.05 of an input token with claude-sonnet-5-5, and a token written
 * to it costs 1.25. A budget that counts each token as one charges the user 20 times the cost of a cached token. A
 * budget that counts only the uncached tokens gives a cached token for nothing, and the AI provider bills it. So a
 * step counts as its uncached input tokens, plus each read token times the share of a read, plus each written token
 * times the share of a write. The shares come from the price table of the model of the step.
 *
 * The output tokens stay one for one: the cache does not change them, and the budget is not a budget in money.
 * Module 33 replaces the count with a budget in USD.
 *
 * A model without a price, and an AI provider that reports no cache counts, give the old count: each input token as
 * one. The count is never lower than the cost of the step.
 */
final class BudgetTokens
{
    public function __construct(private readonly Pricing $pricing) {}

    /**
     * The input tokens of the step for the daily budget, rounded up.
     */
    public function inputTokens(string $model, TextUsage $usage): int
    {
        if (! $this->pricing->knows($model)) {
            return $usage->inputTokens;
        }

        $price = $this->pricing->price($model);
        $read = $usage->cacheReadInputTokens ?? 0;
        $written = $usage->cacheWriteInputTokens ?? 0;

        return (int) ceil(
            ($usage->inputTokens - $read - $written)
            + $read * $price['cache_read'] / $price['input']
            + $written * $price['cache_write'] / $price['input']
        );
    }
}
