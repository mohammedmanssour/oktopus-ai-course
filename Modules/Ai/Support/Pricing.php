<?php

namespace Modules\Ai\Support;

use Modules\Ai\Exceptions\ModelPriceUnknownException;

/**
 * The cost in USD of a token usage, from the price table in Modules/Ai/config/prices.php. The AI provider bills
 * by the token, with one price for the input and one for the output of each model.
 *
 * The table is the one place in Oktopus that knows a price. The evals use it in this module; Module 28 reads
 * the same table for the cost report of each AI feature.
 */
final class Pricing
{
    /**
     * @param  array<string, array{input: float|int, output: float|int, read_on: string}>  $models  by model name: USD for one million input tokens, USD for one million output tokens, and the date the price was read
     */
    public function __construct(private readonly array $models) {}

    public function knows(string $model): bool
    {
        return isset($this->models[$model]);
    }

    /**
     * The price of a model: USD for one million input tokens and for one million output tokens, and the date
     * the price was read.
     *
     * @return array{input: float, output: float, read_on: string}
     *
     * @throws ModelPriceUnknownException when the table has no price for the model
     */
    public function price(string $model): array
    {
        if (! $this->knows($model)) {
            throw ModelPriceUnknownException::forModel($model);
        }

        return [
            'input' => (float) $this->models[$model]['input'],
            'output' => (float) $this->models[$model]['output'],
            'read_on' => $this->models[$model]['read_on'],
        ];
    }

    /**
     * The cost in USD of one usage: the input tokens and the output tokens, each multiplied by its price.
     *
     * @throws ModelPriceUnknownException when the table has no price for the model
     */
    public function cost(string $model, int $inputTokens, int $outputTokens): float
    {
        $price = $this->price($model);

        return ($inputTokens * $price['input'] + $outputTokens * $price['output']) / 1_000_000;
    }
}
