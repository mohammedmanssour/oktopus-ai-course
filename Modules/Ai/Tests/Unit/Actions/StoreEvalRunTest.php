<?php

namespace Modules\Ai\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ai\Actions\StoreEvalRun;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\Check;
use Modules\Ai\Evals\RunSummary;
use Modules\Support\Evals\TriageEval;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StoreEvalRunTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_run_and_each_case_keep_the_tokens_read_from_the_prompt_cache_and_written_to_it(): void
    {
        $summary = new RunSummary(['priority'], [
            CaseResult::scored('demo-1', ['priority' => 'high'], [Check::equal('priority', 'high', 'high')], 4958, 116, cacheReadTokens: 0, cacheWriteTokens: 4954)->withCost(0.013553),
            CaseResult::scored('demo-2', ['priority' => 'low'], [Check::equal('priority', 'low', 'low')], 5915, 122, cacheReadTokens: 4954, cacheWriteTokens: 959)->withCost(0.0041169),
            CaseResult::error('demo-3', 'The assistant is unavailable.'),
        ]);

        $run = StoreEvalRun::make()->handle(new TriageEval, 'claude-sonnet-5-5', null, $summary, 9000);

        $this->assertSame([10873, 4954, 5913], [$run->input_tokens, $run->cache_read_tokens, $run->cache_write_tokens]);
        $this->assertEqualsWithDelta(0.0176699, $run->cost_usd, 0.000001);

        $cases = $run->caseResults()->orderBy('id')->get();

        $this->assertSame([0, 4954, null], $cases->pluck('cache_read_tokens')->all());
        $this->assertSame([4954, 959, null], $cases->pluck('cache_write_tokens')->all());
    }
}
