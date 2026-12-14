<?php

namespace Modules\Ai\Tests\Unit\Enums;

use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\Check;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class EvalCaseStatusTest extends TestCase
{
    #[Test]
    public function the_status_of_a_result_is_one_of_four(): void
    {
        $this->assertSame(EvalCaseStatus::Passed, EvalCaseStatus::of(CaseResult::scored('a', [], [Check::equal('priority', 'high', 'high')], 0, 0)));
        $this->assertSame(EvalCaseStatus::Failed, EvalCaseStatus::of(CaseResult::scored('b', [], [Check::equal('priority', 'high', 'normal')], 0, 0)));
        $this->assertSame(EvalCaseStatus::NotValid, EvalCaseStatus::of(CaseResult::notValid('c', 'cut', 0, 0)));
        $this->assertSame(EvalCaseStatus::Error, EvalCaseStatus::of(CaseResult::error('d', 'cURL error 28')));
    }

    #[Test]
    public function a_result_keeps_the_duration_of_its_request(): void
    {
        $result = CaseResult::scored('a', ['priority' => 'high'], [Check::equal('priority', 'high', 'high')], 2300, 100)->withDuration(1500);

        $this->assertSame(1500, $result->durationMs);
        $this->assertSame(['priority' => 'high'], $result->answer);
        $this->assertTrue($result->passed());
        $this->assertSame(0, CaseResult::error('b', 'x')->durationMs);
    }

    #[Test]
    public function a_result_keeps_the_cost_of_its_request_with_its_duration(): void
    {
        $result = CaseResult::scored('a', ['priority' => 'high'], [Check::equal('priority', 'high', 'high')], 2300, 100)->withDuration(1500)->withCost(0.0056);

        $this->assertSame(0.0056, $result->costUsd);
        $this->assertSame(1500, $result->durationMs);
        $this->assertSame(0.0, CaseResult::error('b', 'x')->costUsd);
    }
}
