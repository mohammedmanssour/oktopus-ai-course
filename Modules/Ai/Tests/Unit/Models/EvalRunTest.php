<?php

namespace Modules\Ai\Tests\Unit\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Evals\FieldScore;
use Modules\Ai\Models\EvalCaseResult;
use Modules\Ai\Models\EvalRun;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvalRunTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_score_is_the_share_of_the_cases_with_an_answer_that_passed_and_null_when_no_case_has_an_answer(): void
    {
        $this->assertSame(1.0, EvalRun::factory()->make()->score());
        $this->assertSame(0.5, EvalRun::factory()->make(['answered' => 4, 'passed' => 2])->score());
        $this->assertNull(EvalRun::factory()->make(['cases' => 3, 'answered' => 0, 'passed' => 0, 'errors' => 3])->score());
    }

    #[Test]
    public function a_run_reads_its_status_and_its_scores_as_typed_values_and_has_its_case_results(): void
    {
        $run = EvalRun::factory()->withTwoFailedPriorities()->create();
        EvalCaseResult::factory()->for($run, 'run')->create();
        $failed = EvalCaseResult::factory()->for($run, 'run')->failedPriority()->create();

        $fresh = EvalRun::query()->findOrFail($run->id);

        $this->assertSame(EvalRunStatus::Completed, $fresh->status);
        $this->assertSame(['correct' => 36, 'scored' => 38], $fresh->scores['priority']);
        $this->assertEquals(new FieldScore('priority', 36, 38), $fresh->fieldScores()[1]);
        $this->assertSame(2, $fresh->caseResults()->count());
        $this->assertTrue($fresh->caseResults()->where('status', EvalCaseStatus::Failed)->sole()->is($failed));
    }

    #[Test]
    public function a_case_result_gives_the_checks_whose_value_is_wrong(): void
    {
        $result = EvalCaseResult::factory()->failedPriority()->make();

        $this->assertSame([['field' => 'priority', 'expected' => 'high', 'actual' => 'normal', 'passed' => false]], $result->failedChecks());
        $this->assertSame([], EvalCaseResult::factory()->make()->failedChecks());
        $this->assertSame([], EvalCaseResult::factory()->error()->make()->failedChecks());
    }
}
