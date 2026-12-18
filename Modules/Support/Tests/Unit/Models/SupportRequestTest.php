<?php

namespace Modules\Support\Tests\Unit\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Support\Data\SupportRequestFilterData;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportRequestTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function its_latest_triage_is_the_last_one_that_the_model_wrote(): void
    {
        $supportRequest = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($supportRequest)->create();
        $last = SupportRequestTriage::factory()->for($supportRequest)->safetyReport()->create();
        SupportRequestTriage::factory()->create();

        $latest = $supportRequest->latestTriage;

        $this->assertNotNull($latest);
        $this->assertTrue($latest->is($last));
        $this->assertSame(SupportRequestCategory::Safety, $latest->category);
        $this->assertSame(SupportRequestPriority::Urgent, $latest->priority);
        $this->assertSame([], $latest->amounts);
    }

    #[Test]
    public function a_support_request_without_a_triage_has_no_latest_triage(): void
    {
        $this->assertNull(SupportRequest::factory()->create()->latestTriage);
    }

    #[Test]
    public function the_support_requests_without_a_usable_triage_are_first_then_the_most_urgent(): void
    {
        $normal = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Normal]);
        $withoutTriage = SupportRequest::factory()->create();
        $low = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Low]);
        $urgent = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Urgent]);
        $failed = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($failed)->failed()->create();
        $high = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::High]);

        $this->assertSame(
            [$withoutTriage->id, $failed->id, $urgent->id, $high->id, $normal->id, $low->id],
            $this->ids(SupportRequest::query()->mostUrgentFirst()),
        );
    }

    #[Test]
    public function the_sequence_uses_the_status_of_the_current_triage(): void
    {
        $failedNow = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Urgent]);
        SupportRequestTriage::factory()->for($failedNow)->failed()->create();
        $completedNow = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($completedNow)->failed()->create();
        SupportRequestTriage::factory()->for($completedNow)->create(['priority' => SupportRequestPriority::Low]);
        $urgent = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Urgent]);

        $this->assertSame(
            [$failedNow->id, $urgent->id, $completedNow->id],
            $this->ids(SupportRequest::query()->mostUrgentFirst()),
        );
    }

    #[Test]
    public function a_filter_leaves_out_a_failed_triage(): void
    {
        $refund = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Refund]);
        SupportRequestTriage::factory()->failed()->create();

        $this->assertSame([$refund->id], $this->idsTriagedAs(['category' => 'refund']));
    }

    #[Test]
    public function in_one_priority_the_support_request_that_was_stored_first_is_first(): void
    {
        $first = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::High]);
        $second = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::High]);
        SupportRequestTriage::factory()->for($first)->create(['priority' => SupportRequestPriority::High]);

        $this->assertSame([$first->id, $second->id], $this->ids(SupportRequest::query()->mostUrgentFirst()));
    }

    #[Test]
    public function the_sequence_uses_the_current_triage_and_not_an_older_one(): void
    {
        $wasUrgent = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Urgent]);
        SupportRequestTriage::factory()->for($wasUrgent)->create(['priority' => SupportRequestPriority::Low]);
        $normal = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Normal]);

        $this->assertSame([$normal->id, $wasUrgent->id], $this->ids(SupportRequest::query()->mostUrgentFirst()));
    }

    #[Test]
    public function the_sequence_gives_each_support_request_its_own_columns(): void
    {
        $supportRequest = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::High]);

        $found = SupportRequest::query()->mostUrgentFirst()->sole();

        $this->assertSame($supportRequest->id, $found->id);
        $this->assertSame($supportRequest->body, $found->body);
        $this->assertEquals($supportRequest->created_at, $found->created_at);
    }

    #[Test]
    public function the_filter_uses_the_category_and_the_priority_of_the_current_triage(): void
    {
        $refund = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Refund, 'priority' => SupportRequestPriority::Normal]);
        $highRefund = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Refund, 'priority' => SupportRequestPriority::High]);
        $highFare = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Fare, 'priority' => SupportRequestPriority::High]);
        $wasRefund = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Refund]);
        SupportRequestTriage::factory()->for($wasRefund)->create(['category' => SupportRequestCategory::Account]);
        SupportRequest::factory()->create();

        $this->assertEqualsCanonicalizing([$refund->id, $highRefund->id], $this->idsTriagedAs(['category' => 'refund']));
        $this->assertEqualsCanonicalizing([$highRefund->id, $highFare->id], $this->idsTriagedAs(['priority' => 'high']));
        $this->assertSame([$highRefund->id], $this->idsTriagedAs(['category' => 'refund', 'priority' => 'high']));
        $this->assertSame([], $this->idsTriagedAs(['category' => 'safety']));
    }

    #[Test]
    public function a_filter_with_no_value_keeps_each_support_request(): void
    {
        $this->supportRequestWithTriage();
        SupportRequest::factory()->create();

        $this->assertCount(2, $this->idsTriagedAs([]));
    }

    #[Test]
    public function the_filter_and_the_sequence_work_together(): void
    {
        $normal = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Refund, 'priority' => SupportRequestPriority::Normal]);
        $high = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Refund, 'priority' => SupportRequestPriority::High]);
        $this->supportRequestWithTriage(['category' => SupportRequestCategory::Fare, 'priority' => SupportRequestPriority::Urgent]);

        $filter = SupportRequestFilterData::fromArray(['category' => 'refund']);

        $this->assertSame(
            [$high->id, $normal->id],
            $this->ids(SupportRequest::query()->triagedAs($filter)->mostUrgentFirst()),
        );
        $this->assertSame(
            [$high->id, $normal->id],
            $this->ids(SupportRequest::query()->mostUrgentFirst()->triagedAs($filter)),
        );
    }

    #[Test]
    public function waiting_for_triage_gives_the_support_requests_without_a_triage_and_the_ones_whose_queued_run_got_no_answer(): void
    {
        $this->supportRequestWithTriage();
        $withoutTriage = SupportRequest::factory()->create();
        $providerError = $this->supportRequestWithTriage(['status' => TriageStatus::Failed, 'failure_reason' => TriageFailureReason::ProviderError]);
        $error = $this->supportRequestWithTriage(['status' => TriageStatus::Failed, 'failure_reason' => TriageFailureReason::Error]);
        $this->supportRequestWithTriage(['status' => TriageStatus::Failed, 'failure_reason' => TriageFailureReason::NotValid]);

        $this->assertSame([$withoutTriage->id, $providerError->id, $error->id], $this->ids(SupportRequest::query()->waitingForTriage()->orderBy('id')));
    }

    #[Test]
    public function a_support_request_with_a_new_triage_after_a_provider_error_does_not_wait(): void
    {
        $supportRequest = $this->supportRequestWithTriage(['status' => TriageStatus::Failed, 'failure_reason' => TriageFailureReason::ProviderError]);
        SupportRequestTriage::factory()->for($supportRequest)->create();

        $this->assertSame([], $this->ids(SupportRequest::query()->waitingForTriage()));
    }

    /**
     * @param  array<string, mixed>  $triage
     */
    private function supportRequestWithTriage(array $triage = []): SupportRequest
    {
        $supportRequest = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($supportRequest)->create($triage);

        return $supportRequest;
    }

    /**
     * @param  array<string, string>  $filter
     * @return list<int>
     */
    private function idsTriagedAs(array $filter): array
    {
        return $this->ids(SupportRequest::query()->triagedAs(SupportRequestFilterData::fromArray($filter)));
    }

    /**
     * The ids of the support requests of the query, in its sequence.
     *
     * @param  Builder<SupportRequest>  $query
     * @return list<int>
     */
    private function ids(Builder $query): array
    {
        return array_values($query->get()->map(fn (SupportRequest $supportRequest): int => $supportRequest->id)->all());
    }
}
