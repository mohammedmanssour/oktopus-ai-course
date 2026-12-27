<?php

namespace Modules\Ai\Tests\Unit\Support;

use Laravel\Ai\Responses\Data\TextUsage;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Exceptions\ModelPriceUnknownException;
use Modules\Ai\Support\Pricing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PricingTest extends TestCase
{
    private const array Sonnet = ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50, 'read_on' => '2026-12-20'];

    #[Test]
    public function the_cost_without_cache_counts_is_the_input_tokens_and_the_output_tokens_each_multiplied_by_its_price(): void
    {
        $pricing = new Pricing(['claude-sonnet-5-5' => self::Sonnet]);

        $this->assertEqualsWithDelta(0.00613, $pricing->cost('claude-sonnet-5-5', 2335, 146), 0.0000001);
        $this->assertEqualsWithDelta(0.232034, $pricing->cost('claude-sonnet-5-5', 90012, 5201), 0.0000001);
        $this->assertSame(0.0, $pricing->cost('claude-sonnet-5-5', 0, 0));
    }

    #[Test]
    public function a_token_read_from_the_cache_and_a_token_written_to_it_each_have_their_price(): void
    {
        $pricing = new Pricing(['claude-sonnet-5-5' => self::Sonnet]);

        // 4 uncached tokens at $2.00, 4,954 written at $2.50, 116 output tokens at $10.00.
        $this->assertEqualsWithDelta(0.013553, $pricing->cost('claude-sonnet-5-5', 4958, 116, 0, 4954), 0.0000001);
        // 2 uncached tokens at $2.00, 4,954 read at $0.10, 959 written at $2.50, 122 output tokens at $10.00.
        $this->assertEqualsWithDelta(0.0041169, $pricing->cost('claude-sonnet-5-5', 5915, 122, 4954, 959), 0.0000001);
    }

    #[Test]
    public function the_cost_of_a_usage_of_the_sdk_reads_its_cache_counts_and_null_counts_are_the_cost_with_two_prices(): void
    {
        $pricing = new Pricing(['claude-sonnet-5-5' => self::Sonnet]);

        $this->assertSame(
            $pricing->cost('claude-sonnet-5-5', 5915, 122, 4954, 959),
            $pricing->costOf('claude-sonnet-5-5', new TextUsage(5915, 122, cacheReadInputTokens: 4954, cacheWriteInputTokens: 959)),
        );
        $this->assertSame(
            $pricing->cost('claude-sonnet-5-5', 2335, 146),
            $pricing->costOf('claude-sonnet-5-5', new TextUsage(2335, 146)),
        );
    }

    #[Test]
    public function each_model_of_the_price_table_has_four_prices_and_the_date_they_were_read(): void
    {
        $models = (require __DIR__.'/../../../config/prices.php')['models'];
        $pricing = new Pricing($models);
        $names = array_filter(array_keys($models), is_string(...));

        $this->assertNotEmpty($names);
        $this->assertCount(count($models), $names);

        foreach ($names as $model) {
            $price = $pricing->price($model);

            $this->assertTrue($pricing->knows($model));
            $this->assertGreaterThan(0, $price['input'], $model);
            $this->assertGreaterThan($price['input'], $price['output'], $model);
            $this->assertGreaterThan(0, $price['cache_read'], $model);
            $this->assertLessThan($price['input'], $price['cache_read'], $model);
            $this->assertGreaterThanOrEqual($price['input'], $price['cache_write'], $model);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $price['read_on'], $model);
            $this->assertGreaterThan(0, $pricing->cost($model, 2335, 146), $model);
        }
    }

    #[Test]
    public function a_model_that_is_not_in_the_table_has_no_price_and_no_cost(): void
    {
        $pricing = new Pricing(['claude-sonnet-5-5' => self::Sonnet]);

        $this->assertFalse($pricing->knows('claude-opus-4-1'));

        $this->expectException(ModelPriceUnknownException::class);
        $this->expectExceptionMessage('No price is known for the model claude-opus-4-1. Add it to Modules/Ai/config/prices.php with the date you read it.');

        $pricing->cost('claude-opus-4-1', 2335, 146);
    }

    #[Test]
    public function an_embedding_request_costs_its_input_tokens_at_the_one_price_of_the_embedding_model(): void
    {
        $pricing = new Pricing([], ['voyage-4' => ['input' => 0.06, 'read_on' => '2026-12-22']]);

        $this->assertTrue($pricing->knowsEmbeddingModel('voyage-4'));
        // 16,450 tokens at $0.06 for one million.
        $this->assertEqualsWithDelta(0.000987, $pricing->embeddingCost('voyage-4', 16_450), 1e-12);
        $this->assertSame(0.0, $pricing->embeddingCost('voyage-4', 0));
    }

    #[Test]
    public function the_kind_of_a_model_selects_its_table_and_an_embedding_model_bills_only_its_input_tokens(): void
    {
        $pricing = new Pricing(['claude-sonnet-5-5' => self::Sonnet], ['voyage-4' => ['input' => 0.06, 'read_on' => '2026-12-22']]);

        $this->assertTrue($pricing->knowsModel(ModelKind::Text, 'claude-sonnet-5-5'));
        $this->assertFalse($pricing->knowsModel(ModelKind::Text, 'voyage-4'));
        $this->assertTrue($pricing->knowsModel(ModelKind::Embedding, 'voyage-4'));
        $this->assertFalse($pricing->knowsModel(ModelKind::Embedding, 'claude-sonnet-5-5'));

        $this->assertSame(['input' => 0.06, 'read_on' => '2026-12-22'], $pricing->embeddingPrice('voyage-4'));
        $this->assertSame($pricing->cost('claude-sonnet-5-5', 2335, 146, 1000, 200), $pricing->costFor(ModelKind::Text, 'claude-sonnet-5-5', 2335, 146, 1000, 200));
        $this->assertEqualsWithDelta(0.000987, $pricing->costFor(ModelKind::Embedding, 'voyage-4', 16_450, 99, 1000, 200), 1e-12);
    }

    #[Test]
    public function an_embedding_model_that_is_not_in_the_table_has_no_price_and_no_cost(): void
    {
        $pricing = new Pricing(['claude-sonnet-5-5' => self::Sonnet], ['voyage-4' => ['input' => 0.06, 'read_on' => '2026-12-22']]);

        $this->assertFalse($pricing->knowsEmbeddingModel('voyage-4-large'));
        $this->assertFalse($pricing->knowsEmbeddingModel('claude-sonnet-5-5'));
        $this->assertFalse($pricing->knows('voyage-4'));

        $this->expectException(ModelPriceUnknownException::class);
        $this->expectExceptionMessage('No price is known for the model voyage-4-large.');

        $pricing->embeddingCost('voyage-4-large', 100);
    }

    #[Test]
    public function each_embedding_model_of_the_price_table_has_a_price_and_the_date_it_was_read(): void
    {
        $models = (require __DIR__.'/../../../config/prices.php')['embedding_models'];
        $pricing = new Pricing([], $models);

        $this->assertNotEmpty($models);

        foreach ($models as $model => $price) {
            $this->assertTrue($pricing->knowsEmbeddingModel($model));
            $this->assertGreaterThan(0, $price['input'], $model);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $price['read_on'], $model);
        }
    }

    #[Test]
    public function a_model_without_its_cache_prices_has_no_price(): void
    {
        // A price table of Module 4, before the cache prices existed.
        /** @phpstan-ignore argument.type */
        $pricing = new Pricing(['claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'read_on' => '2026-12-14']]);

        $this->assertFalse($pricing->knows('claude-sonnet-5-5'));

        $this->expectException(ModelPriceUnknownException::class);

        $pricing->cost('claude-sonnet-5-5', 2335, 146);
    }

    #[Test]
    public function a_reranking_request_costs_its_tokens_at_the_price_of_the_reranking_model(): void
    {
        $pricing = new Pricing([], [], (require __DIR__.'/../../../config/prices.php')['reranking_models']);

        // 2,950 tokens at $0.05 for one million.
        $this->assertEqualsWithDelta(0.0001475, $pricing->rerankingCost('rerank-3', 2_950), 1e-12);
        $this->assertFalse($pricing->knowsRerankingModel('voyage-4'));
        $this->expectException(ModelPriceUnknownException::class);

        $pricing->rerankingCost('voyage-4', 2_950);
    }
}
