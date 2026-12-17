<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Support\Actions\FailSupportRequestDraft;
use Modules\Support\Enums\DraftFailureReason;
use Modules\Support\Enums\DraftStatus;
use Modules\Support\Models\SupportRequestDraft;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FailSupportRequestDraftTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_marks_a_pending_draft_failed_with_the_reason_and_without_a_text(): void
    {
        $draft = SupportRequestDraft::factory()->pending()->create();

        $failed = FailSupportRequestDraft::make()->handle($draft, DraftFailureReason::ProviderError);

        $this->assertSame([
            'status' => DraftStatus::Failed,
            'failure_reason' => DraftFailureReason::ProviderError,
            'text' => null,
            'model' => null,
        ], $failed->fresh()?->only(['status', 'failure_reason', 'text', 'model']));
    }

    #[Test]
    public function it_writes_a_warning_with_the_reason(): void
    {
        $draft = SupportRequestDraft::factory()->pending()->create();
        Log::shouldReceive('warning')->once()->with('A draft answer failed.', [
            'draft_id' => $draft->id,
            'admin_id' => $draft->admin_id,
            'support_request_id' => $draft->support_request_id,
            'reason' => 'worker_stopped',
        ]);

        FailSupportRequestDraft::make()->handle($draft, DraftFailureReason::WorkerStopped);
    }

    #[Test]
    public function a_completed_draft_stays_completed(): void
    {
        $draft = SupportRequestDraft::factory()->create();

        $result = FailSupportRequestDraft::make()->handle($draft, DraftFailureReason::Error);

        $this->assertSame(DraftStatus::Completed, $result->status);
        $this->assertNull($result->failure_reason);
        $this->assertNotNull($result->text);
    }

    #[Test]
    public function a_failed_draft_keeps_its_first_reason(): void
    {
        $draft = SupportRequestDraft::factory()->failed(DraftFailureReason::ProviderError)->create();

        $result = FailSupportRequestDraft::make()->handle($draft, DraftFailureReason::NotQueued);

        $this->assertSame(DraftFailureReason::ProviderError, $result->failure_reason);
    }
}
