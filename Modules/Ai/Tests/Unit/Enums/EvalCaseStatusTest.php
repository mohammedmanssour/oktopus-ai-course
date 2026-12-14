<?php

namespace Modules\Ai\Tests\Unit\Enums;

use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Scorers\ExactMatch;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class EvalCaseStatusTest extends TestCase
{
    #[Test]
    public function the_status_of_a_result_is_one_of_four(): void
    {
        $this->assertSame(EvalCaseStatus::Passed, EvalCaseStatus::of($this->accepted('high')));
        $this->assertSame(EvalCaseStatus::Failed, EvalCaseStatus::of($this->accepted('normal')));
        $this->assertSame(EvalCaseStatus::NotValid, EvalCaseStatus::of(new CaseResult($this->evalCase(), Output::notValid('cut', 0, 0))));
        $this->assertSame(EvalCaseStatus::Error, EvalCaseStatus::of(new CaseResult($this->evalCase(), Output::error('cURL error 28'))));
    }

    #[Test]
    public function a_result_keeps_the_duration_of_its_request(): void
    {
        $result = new CaseResult($this->evalCase(), Output::of(['priority' => 'high'], 2300, 100), durationMs: 1500);

        $this->assertSame(1500, $result->durationMs);
        $this->assertSame(['priority' => 'high'], $result->output->value);
        $this->assertSame(0, (new CaseResult($this->evalCase(), Output::error('x')))->durationMs);
    }

    #[Test]
    public function a_result_keeps_the_cost_of_its_request_with_its_duration(): void
    {
        $result = new CaseResult($this->evalCase(), Output::of(['priority' => 'high'], 2300, 100), durationMs: 1500, costUsd: 0.0056);

        $this->assertSame(0.0056, $result->costUsd);
        $this->assertSame(1500, $result->durationMs);
        $this->assertSame(0.0, (new CaseResult($this->evalCase(), Output::error('x')))->costUsd);
    }

    /**
     * The result of an accepted output with this priority, for a case that expects `high`.
     */
    private function accepted(string $priority): CaseResult
    {
        $output = Output::of(['priority' => $priority], 0, 0);

        return new CaseResult($this->evalCase(), $output, array_filter([ExactMatch::field('priority')->score($output->value ?? [], $this->evalCase()->expected)]));
    }

    private function evalCase(): EvalCase
    {
        return new EvalCase('a', 'demo', [], ['priority' => 'high']);
    }
}
