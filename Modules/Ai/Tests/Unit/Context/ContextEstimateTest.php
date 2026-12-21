<?php

namespace Modules\Ai\Tests\Unit\Context;

use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContextEstimateTest extends TestCase
{
    #[Test]
    public function it_estimates_the_tokens_of_a_step_from_its_characters_with_one_ratio_for_text_and_one_for_tool_results(): void
    {
        config(['inspector.characters_per_token' => ['text' => 2.7, 'tool_results' => 1.6, 'conversation_summary' => 2.0], 'inspector.estimate_margin' => 0]);

        $sizes = new ContextSizes(instructions: 9349, toolDefinitions: 3629, userMessages: 402, toolResults: ['ListTrips' => 1600]);

        // 13,380 characters of text are 4,955.6 tokens, and 1,600 characters of tool results are 1,000.
        $this->assertSame(5956, ContextEstimate::tokens($sizes));
    }

    #[Test]
    public function the_history_counts_as_text_and_as_tool_results(): void
    {
        config(['inspector.characters_per_token' => ['text' => 2.7, 'tool_results' => 1.6, 'conversation_summary' => 2.0], 'inspector.estimate_margin' => 0]);

        $this->assertSame(1000 + 2000, ContextEstimate::tokens(new ContextSizes(historyMessages: 2700, historyToolResults: 3200)));
    }

    #[Test]
    public function the_conversation_summary_has_its_own_ratio(): void
    {
        config(['inspector.characters_per_token' => ['text' => 2.7, 'tool_results' => 1.6, 'conversation_summary' => 2.0], 'inspector.estimate_margin' => 0]);

        $this->assertSame(1000 + 2000, ContextEstimate::tokens(new ContextSizes(historyMessages: 2700, conversationSummary: 4000)));
    }

    #[Test]
    public function it_adds_the_margin_and_rounds_up(): void
    {
        config(['inspector.characters_per_token' => ['text' => 2.7, 'tool_results' => 1.6, 'conversation_summary' => 2.0], 'inspector.estimate_margin' => 0.05]);

        $this->assertSame(1050, ContextEstimate::tokens(new ContextSizes(instructions: 2700)));
        $this->assertSame(2, ContextEstimate::tokens(new ContextSizes(instructions: 3)));
    }

    #[Test]
    public function the_configuration_has_the_measured_ratios_and_a_margin_above_the_largest_measured_error(): void
    {
        $this->assertSame(['text' => 2.7, 'tool_results' => 1.6, 'conversation_summary' => 2.0], config('inspector.characters_per_token'));
        $this->assertSame(0.10, config('inspector.estimate_margin'));
    }

    #[Test]
    public function a_step_without_characters_has_zero_tokens(): void
    {
        $this->assertSame(0, ContextEstimate::tokens(new ContextSizes));
    }
}
