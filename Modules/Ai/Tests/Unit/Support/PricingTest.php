<?php

namespace Modules\Ai\Tests\Unit\Support;

use Modules\Ai\Exceptions\ModelPriceUnknownException;
use Modules\Ai\Support\Pricing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PricingTest extends TestCase
{
    #[Test]
    public function the_cost_is_the_input_tokens_and_the_output_tokens_each_multiplied_by_its_price(): void
    {
        $pricing = new Pricing(['claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'read_on' => '2026-12-14']]);

        $this->assertEqualsWithDelta(0.00613, $pricing->cost('claude-sonnet-5-5', 2335, 146), 0.0000001);
        $this->assertEqualsWithDelta(0.232034, $pricing->cost('claude-sonnet-5-5', 90012, 5201), 0.0000001);
        $this->assertSame(0.0, $pricing->cost('claude-sonnet-5-5', 0, 0));
    }

    #[Test]
    public function each_model_of_the_price_table_has_a_price_above_zero_and_the_date_it_was_read(): void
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
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $price['read_on'], $model);
            $this->assertGreaterThan(0, $pricing->cost($model, 2335, 146), $model);
        }
    }

    #[Test]
    public function a_model_that_is_not_in_the_table_has_no_price_and_no_cost(): void
    {
        $pricing = new Pricing(['claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'read_on' => '2026-12-14']]);

        $this->assertFalse($pricing->knows('claude-opus-4-1'));

        $this->expectException(ModelPriceUnknownException::class);
        $this->expectExceptionMessage('No price is known for the model claude-opus-4-1. Add it to Modules/Ai/config/prices.php with the date you read it.');

        $pricing->cost('claude-opus-4-1', 2335, 146);
    }
}
