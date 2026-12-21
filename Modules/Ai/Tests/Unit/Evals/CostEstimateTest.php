<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\CostEstimate;
use Modules\Ai\Models\EvalRun;
use Modules\Ai\Support\Pricing;
use Modules\Support\Evals\TriageEval;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CostEstimateTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function without_a_completed_run_the_estimate_uses_the_first_run_tokens_of_the_configuration(): void
    {
        config(['evals.first_run_tokens' => ['input' => 2500, 'output' => 200]]);

        $estimate = CostEstimate::for(new TriageEval, 'claude-sonnet-5-5', 38, $this->pricing());

        $this->assertEqualsWithDelta(0.266, $estimate->usd, 0.0000001);
        $this->assertSame([38, 2500, 200, null], [$estimate->cases, $estimate->inputTokensPerCase, $estimate->outputTokensPerCase, $estimate->fromRunId]);
        $this->assertSame('the first-run tokens of the configuration', $estimate->basis());
    }

    #[Test]
    public function with_a_completed_run_the_estimate_uses_its_mean_tokens_for_each_case_with_an_answer(): void
    {
        EvalRun::factory()->create(['input_tokens' => 50000, 'output_tokens' => 2000, 'answered' => 20]);
        $last = EvalRun::factory()->create(['input_tokens' => 90012, 'output_tokens' => 5201, 'answered' => 38]);

        $estimate = CostEstimate::for(new TriageEval, 'claude-sonnet-5-5', 10, $this->pricing());

        $this->assertSame([10, 2369, 137, $last->id], [$estimate->cases, $estimate->inputTokensPerCase, $estimate->outputTokensPerCase, $estimate->fromRunId]);
        $this->assertEqualsWithDelta(10 * (2369 * 2.00 + 137 * 10.00) / 1_000_000, $estimate->usd, 0.0000001);
        $this->assertSame("the mean tokens of run {$last->id}", $estimate->basis());
    }

    #[Test]
    public function with_a_completed_run_that_has_cache_counts_the_estimate_prices_its_mean_cached_tokens(): void
    {
        $last = EvalRun::factory()->create(['input_tokens' => 90000, 'output_tokens' => 5000, 'cache_read_tokens' => 72000, 'cache_write_tokens' => 9000, 'answered' => 36]);

        $estimate = CostEstimate::for(new TriageEval, 'claude-sonnet-5-5', 10, $this->pricing());

        $this->assertSame($last->id, $estimate->fromRunId);
        // For each case: 2,500 input tokens, of which 2,000 read and 250 written, and 139 output tokens.
        $this->assertEqualsWithDelta(10 * (250 * 2.00 + 2000 * 0.10 + 250 * 2.50 + 139 * 10.00) / 1_000_000, $estimate->usd, 0.0000001);
    }

    #[Test]
    public function a_run_that_stopped_at_the_limit_a_run_without_a_scored_case_and_a_run_of_another_eval_are_not_the_basis(): void
    {
        $completed = EvalRun::factory()->create(['input_tokens' => 90012, 'output_tokens' => 5201, 'answered' => 38]);
        EvalRun::factory()->create(['status' => EvalRunStatus::StoppedAtLimit, 'cases' => 4, 'answered' => 4, 'passed' => 4, 'input_tokens' => 9200, 'output_tokens' => 400]);
        EvalRun::factory()->create(['cases' => 2, 'answered' => 0, 'passed' => 0, 'errors' => 2, 'input_tokens' => 0, 'output_tokens' => 0]);
        EvalRun::factory()->create(['eval' => 'drafts', 'input_tokens' => 1000, 'output_tokens' => 1000]);

        $estimate = CostEstimate::for(new TriageEval, 'claude-sonnet-5-5', 38, $this->pricing());

        $this->assertSame($completed->id, $estimate->fromRunId);
        $this->assertSame([2369, 137], [$estimate->inputTokensPerCase, $estimate->outputTokensPerCase]);
    }

    #[Test]
    public function the_estimate_uses_the_prices_of_the_model_of_the_run(): void
    {
        config(['evals.first_run_tokens' => ['input' => 2500, 'output' => 200]]);

        $sonnet = CostEstimate::for(new TriageEval, 'claude-sonnet-5-5', 38, $this->pricing());
        $haiku = CostEstimate::for(new TriageEval, 'claude-haiku-5-5', 38, $this->pricing());

        $this->assertEqualsWithDelta(0.266, $sonnet->usd, 0.0000001);
        $this->assertEqualsWithDelta(0.0133, $haiku->usd, 0.0000001);
    }

    private function pricing(): Pricing
    {
        return new Pricing([
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50, 'read_on' => '2026-12-20'],
            'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125, 'read_on' => '2026-12-20'],
        ]);
    }
}
