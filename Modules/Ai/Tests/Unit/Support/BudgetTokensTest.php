<?php

namespace Modules\Ai\Tests\Unit\Support;

use Laravel\Ai\Responses\Data\TextUsage;
use Modules\Ai\Support\BudgetTokens;
use Modules\Ai\Support\Pricing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class BudgetTokensTest extends TestCase
{
    #[Test]
    public function a_step_without_cache_counts_counts_each_input_token_as_one(): void
    {
        $this->assertSame(4958, $this->budgetTokens()->inputTokens('claude-sonnet-5-5', new TextUsage(4958, 116)));
        $this->assertSame(4958, $this->budgetTokens()->inputTokens('claude-sonnet-5-5', new TextUsage(4958, 116, 0, 0)));
    }

    #[Test]
    public function a_read_token_counts_as_the_share_of_a_read_and_a_written_token_as_the_share_of_a_write(): void
    {
        // claude-sonnet-5-5: a read is 0.10 / 2.00 = 0.05, a write is 2.50 / 2.00 = 1.25.
        $this->assertSame(6197, $this->budgetTokens()->inputTokens('claude-sonnet-5-5', new TextUsage(4958, 116, 0, 4954)));
        $this->assertSame(1449, $this->budgetTokens()->inputTokens('claude-sonnet-5-5', new TextUsage(5915, 122, 4954, 959)));

        // claude-haiku-5-5: a read is 0.01 / 0.10 = 0.1 of its input price, not 0.05.
        $this->assertSame(500, $this->budgetTokens()->inputTokens('claude-haiku-5-5', new TextUsage(4958, 116, 4954, 0)));
    }

    #[Test]
    public function the_count_is_rounded_up_so_it_is_never_lower_than_the_cost(): void
    {
        $this->assertSame(1, $this->budgetTokens()->inputTokens('claude-sonnet-5-5', new TextUsage(1, 0, 1, 0)));
    }

    #[Test]
    public function a_model_without_a_price_counts_each_input_token_as_one(): void
    {
        $this->assertSame(5915, $this->budgetTokens()->inputTokens('claude-opus-4-1', new TextUsage(5915, 122, 4954, 959)));
    }

    private function budgetTokens(): BudgetTokens
    {
        return new BudgetTokens(new Pricing([
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50, 'read_on' => '2026-12-20'],
            'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125, 'read_on' => '2026-12-20'],
        ]));
    }
}
