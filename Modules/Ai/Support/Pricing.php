<?php

namespace Modules\Ai\Support;

use Laravel\Ai\Responses\Data\TextUsage;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Exceptions\ModelPriceUnknownException;

/**
 * The cost in USD of a token usage, from the price table in Modules/Ai/config/prices.php. The AI provider bills
 * by the token, with four prices for each model: an input token, an output token, an input token read from the
 * prompt cache, and an input token written to it (ADR 0025).
 *
 * The SDK counts the cached tokens in the input tokens: inputTokens is each input token, and the two cache counts
 * are parts of it. So the cost takes the input tokens and the two parts, and the price of an input token applies to
 * the rest. An AI provider that reports no cache counts gives null, and the cost is the cost with two prices.
 *
 * An embedding model has one price, for an input token (embeddingCost()). It has its own table, because a text
 * model needs its four prices and an embedding model has one (ADR 0031). An eval names the kind of its model
 * (ModelKind), and knowsModel() and costFor() select the table of that kind.
 *
 * A reranking model has one price too, in its own table (rerankingCost(), ADR 0052).
 *
 * The table is the one place in Oktopus that knows a price. The evals, the conversation command, the daily
 * budget (BudgetTokens), the embeddings (EmbedTexts), and the reranker (RerankTexts) use it; Module 28 reads the same table for the cost
 * report of each AI feature.
 */
final class Pricing
{
    /**
     * @param  array<string, array{input: float|int, output: float|int, cache_read: float|int, cache_write: float|int, read_on: string}>  $models  by model name: USD for one million tokens of each kind, and the date the prices were read
     * @param  array<string, array{input: float|int, read_on: string}>  $embeddingModels  by embedding model name: USD for one million input tokens, and the date the price was read
     * @param  array<string, array{input: float|int, read_on: string}>  $rerankingModels  by reranking model name: USD for one million input tokens, and the date the price was read
     */
    public function __construct(private readonly array $models, private readonly array $embeddingModels = [], private readonly array $rerankingModels = []) {}

    /**
     * True when the table has the four prices of the model.
     */
    public function knows(string $model): bool
    {
        return isset(
            $this->models[$model]['input'],
            $this->models[$model]['output'],
            $this->models[$model]['cache_read'],
            $this->models[$model]['cache_write'],
        );
    }

    /**
     * The prices of a model, in USD for one million tokens, and the date the prices were read.
     *
     * @return array{input: float, output: float, cache_read: float, cache_write: float, read_on: string}
     *
     * @throws ModelPriceUnknownException when the table has no price for the model, or not each of its four prices
     */
    public function price(string $model): array
    {
        if (! $this->knows($model)) {
            throw ModelPriceUnknownException::forModel($model);
        }

        return [
            'input' => (float) $this->models[$model]['input'],
            'output' => (float) $this->models[$model]['output'],
            'cache_read' => (float) $this->models[$model]['cache_read'],
            'cache_write' => (float) $this->models[$model]['cache_write'],
            'read_on' => $this->models[$model]['read_on'],
        ];
    }

    /**
     * The cost in USD of one usage. The input tokens include the two cache counts, as the SDK counts them: the
     * tokens read from the cache and the tokens written to it each have their price, and the rest of the input
     * tokens have the input price. Null for a count that the AI provider did not report.
     *
     * @throws ModelPriceUnknownException when the table has no price for the model
     */
    public function cost(string $model, int $inputTokens, int $outputTokens, ?int $cacheReadTokens = null, ?int $cacheWriteTokens = null): float
    {
        $price = $this->price($model);
        $read = $cacheReadTokens ?? 0;
        $written = $cacheWriteTokens ?? 0;

        return (($inputTokens - $read - $written) * $price['input']
            + $read * $price['cache_read']
            + $written * $price['cache_write']
            + $outputTokens * $price['output']) / 1_000_000;
    }

    /**
     * The cost in USD of the usage of a response of the SDK: a step, a run, or a structured answer.
     *
     * @throws ModelPriceUnknownException when the table has no price for the model
     */
    public function costOf(string $model, TextUsage $usage): float
    {
        return $this->cost($model, $usage->inputTokens, $usage->outputTokens, $usage->cacheReadInputTokens, $usage->cacheWriteInputTokens);
    }

    /**
     * True when the table has the price of the embedding model.
     */
    public function knowsEmbeddingModel(string $model): bool
    {
        return isset($this->embeddingModels[$model]['input']);
    }

    /**
     * The price of an embedding model, in USD for one million input tokens, and the date the price was read.
     *
     * @return array{input: float, read_on: string}
     *
     * @throws ModelPriceUnknownException when the table has no price for the embedding model
     */
    public function embeddingPrice(string $model): array
    {
        if (! $this->knowsEmbeddingModel($model)) {
            throw ModelPriceUnknownException::forModel($model);
        }

        return [
            'input' => (float) $this->embeddingModels[$model]['input'],
            'read_on' => $this->embeddingModels[$model]['read_on'],
        ];
    }

    /**
     * The cost in USD of the input tokens of one embedding request.
     *
     * @throws ModelPriceUnknownException when the table has no price for the embedding model
     */
    public function embeddingCost(string $model, int $tokens): float
    {
        return $tokens * $this->embeddingPrice($model)['input'] / 1_000_000;
    }

    /**
     * True when the table has the price of the reranking model.
     */
    public function knowsRerankingModel(string $model): bool
    {
        return isset($this->rerankingModels[$model]['input']);
    }

    /**
     * The cost in USD of the tokens of one reranking request, as the AI provider counted them.
     *
     * @throws ModelPriceUnknownException when the table has no price for the reranking model
     */
    public function rerankingCost(string $model, int $tokens): float
    {
        if (! $this->knowsRerankingModel($model)) {
            throw ModelPriceUnknownException::forModel($model);
        }

        return $tokens * (float) $this->rerankingModels[$model]['input'] / 1_000_000;
    }

    /**
     * True when the table of the kind has the prices of the model.
     */
    public function knowsModel(ModelKind $kind, string $model): bool
    {
        return match ($kind) {
            ModelKind::Text => $this->knows($model),
            ModelKind::Embedding => $this->knowsEmbeddingModel($model),
        };
    }

    /**
     * The cost in USD of one usage of a model of the kind. An embedding model bills the input tokens only: it writes
     * no output and has no prompt cache, so the other counts are not a part of its cost.
     *
     * @throws ModelPriceUnknownException when the table of the kind has no price for the model
     */
    public function costFor(ModelKind $kind, string $model, int $inputTokens, int $outputTokens = 0, ?int $cacheReadTokens = null, ?int $cacheWriteTokens = null): float
    {
        return match ($kind) {
            ModelKind::Text => $this->cost($model, $inputTokens, $outputTokens, $cacheReadTokens, $cacheWriteTokens),
            ModelKind::Embedding => $this->embeddingCost($model, $inputTokens),
        };
    }
}
