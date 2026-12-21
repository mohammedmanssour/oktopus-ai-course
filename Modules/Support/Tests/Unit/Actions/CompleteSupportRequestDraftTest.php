<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Support\Actions\CompleteSupportRequestDraft;
use Modules\Support\Enums\DraftFailureReason;
use Modules\Support\Enums\DraftStatus;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Tests\Support\MakesAnswers;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CompleteSupportRequestDraftTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    #[Test]
    public function it_completes_a_pending_draft_with_the_text_and_what_wrote_it(): void
    {
        $draft = SupportRequestDraft::factory()->pending()->create();

        $completed = CompleteSupportRequestDraft::make()->handle($draft, $this->answer(9986, 496));

        $this->assertSame([
            'status' => DraftStatus::Completed,
            'failure_reason' => null,
            'text' => self::AnswerText,
            'is_complete' => true,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 9986,
            'output_tokens' => 496,
        ], $completed->fresh()?->only(['status', 'failure_reason', 'text', 'is_complete', 'model', 'input_tokens', 'output_tokens']));
        $this->assertSame($draft->invocation_id, $completed->invocation_id);
    }

    #[Test]
    public function a_draft_answer_at_a_limit_is_stored_as_not_complete(): void
    {
        $draft = SupportRequestDraft::factory()->pending()->create();

        $completed = CompleteSupportRequestDraft::make()->handle($draft, $this->answer(isComplete: false, reachedStepLimit: true));

        $this->assertSame(DraftStatus::Completed, $completed->status);
        $this->assertFalse($completed->is_complete);
    }

    #[Test]
    public function it_writes_the_meta_of_the_run_to_the_log_and_not_the_text(): void
    {
        $draft = SupportRequestDraft::factory()->pending()->create();
        Log::shouldReceive('info')->once()->with('The model wrote a draft answer.', [
            'draft_id' => $draft->id,
            'admin_id' => $draft->admin_id,
            'support_request_id' => $draft->support_request_id,
            'instructions_version' => 'a1b2c3d4',
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 9986,
            'output_tokens' => 496,
            'cache_read_tokens' => null,
            'cache_write_tokens' => null,
            'is_complete' => true,
            'steps' => 1,
            'tool_calls' => 0,
            'reached_step_limit' => false,
            'reached_context_limit' => false,
            'invocation_id' => null,
        ]);

        CompleteSupportRequestDraft::make()->handle($draft, $this->answer(9986, 496));
    }

    #[Test]
    public function a_draft_that_is_failed_already_stays_failed(): void
    {
        $draft = SupportRequestDraft::factory()->failed(DraftFailureReason::WorkerStopped)->create();

        $result = CompleteSupportRequestDraft::make()->handle($draft, $this->answer());

        $this->assertSame(DraftStatus::Failed, $result->status);
        $this->assertSame(DraftFailureReason::WorkerStopped, $result->failure_reason);
        $this->assertNull($result->text);
    }
}
