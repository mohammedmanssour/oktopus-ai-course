<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Support\Actions\StoreFailedTriage;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StoreFailedTriageTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_stores_a_failed_triage_with_the_reason_the_tries_and_no_model_and_no_tokens(): void
    {
        $supportRequest = SupportRequest::factory()->create();

        $triage = StoreFailedTriage::make()->handle($supportRequest, TriageFailureReason::ProviderError, 4);

        $this->assertSame(1, SupportRequestTriage::query()->count());
        $this->assertSame([
            'support_request_id' => $supportRequest->id,
            'status' => TriageStatus::Failed,
            'failure_reason' => TriageFailureReason::ProviderError,
            'failed_fields' => null,
            'attempts' => 4,
            'category' => null,
            'priority' => null,
            'language' => null,
            'summary' => null,
            'is_safety_report' => null,
            'amounts' => null,
            'model' => null,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'instructions_version' => (new SupportRequestTriageAgent)->instructionsVersion(),
        ], $triage->fresh()?->only([
            'support_request_id', 'status', 'failure_reason', 'failed_fields', 'attempts', 'category', 'priority', 'language',
            'summary', 'is_safety_report', 'amounts', 'model', 'input_tokens', 'output_tokens', 'instructions_version',
        ]));
    }

    #[Test]
    public function the_list_of_the_admin_puts_its_support_request_first(): void
    {
        $urgent = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->safetyReport()->for($urgent)->create();
        $failed = SupportRequest::factory()->create();

        StoreFailedTriage::make()->handle($failed, TriageFailureReason::ProviderError, 4);

        $this->assertSame([$failed->id, $urgent->id], SupportRequest::query()->mostUrgentFirst()->pluck('id')->all());
    }

    #[Test]
    public function it_writes_an_error_with_the_reason_and_without_the_text_of_the_writer(): void
    {
        $supportRequest = SupportRequest::factory()->create();
        Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'The triage failed. An admin must read the support request.'
            && $context['support_request_id'] === $supportRequest->id
            && $context['attempts'] === 4
            && $context['reason'] === 'provider_error'
            && ! str_contains((string) json_encode($context), $supportRequest->body));

        StoreFailedTriage::make()->handle($supportRequest, TriageFailureReason::ProviderError, 4);
    }
}
