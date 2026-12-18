<?php

namespace Modules\Support\Tests\Unit\Events;

use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Events\SupportRequestBroadcast;
use Modules\Support\Events\SupportRequestNeedsAHuman;
use Modules\Support\Events\UrgentSupportRequest;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SupportRequestBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private const string Body = 'The rider on my last trip was aggressive. I do not feel safe.';

    /**
     * @param  class-string<SupportRequestBroadcast>  $event
     */
    #[Test]
    #[TestWith([SupportRequestNeedsAHuman::class])]
    #[TestWith([UrgentSupportRequest::class])]
    public function it_goes_to_the_private_channel_of_the_admins_and_to_no_other_channel(string $event): void
    {
        $channel = (new $event(SupportRequestTriage::factory()->create()))->broadcastOn();

        $this->assertSame('private-admins.support', $channel->name);
    }

    #[Test]
    public function each_event_has_its_name_and_is_broadcast_in_the_worker(): void
    {
        $triage = SupportRequestTriage::factory()->create();

        $this->assertSame('support_request.needs_a_human', (new SupportRequestNeedsAHuman($triage))->broadcastAs());
        $this->assertSame('support_request.urgent', (new UrgentSupportRequest($triage))->broadcastAs());
        $this->assertInstanceOf(ShouldBroadcastNow::class, new UrgentSupportRequest($triage));
    }

    #[Test]
    public function an_urgent_support_request_gives_the_ids_the_app_and_what_the_triage_decided(): void
    {
        $supportRequest = SupportRequest::factory()->fromDriverApp()->create(['body' => self::Body]);
        $triage = SupportRequestTriage::factory()->safetyReport()->for($supportRequest)->create();

        $this->assertSame([
            'support_request_id' => $supportRequest->id,
            'channel' => 'driver-app',
            'triage_id' => $triage->id,
            'status' => 'completed',
            'failure_reason' => null,
            'category' => 'safety',
            'priority' => 'urgent',
        ], (new UrgentSupportRequest($triage))->broadcastWith());
    }

    #[Test]
    public function a_support_request_that_needs_a_human_gives_the_reason_and_no_priority(): void
    {
        $triage = SupportRequestTriage::factory()->failed()->create(['failure_reason' => TriageFailureReason::ProviderError]);

        $this->assertSame([
            'support_request_id' => $triage->support_request_id,
            'channel' => 'user-app',
            'triage_id' => $triage->id,
            'status' => 'failed',
            'failure_reason' => 'provider_error',
            'category' => null,
            'priority' => null,
        ], (new SupportRequestNeedsAHuman($triage))->broadcastWith());
    }

    /**
     * @param  class-string<SupportRequestBroadcast>  $event
     */
    #[Test]
    #[TestWith([SupportRequestNeedsAHuman::class])]
    #[TestWith([UrgentSupportRequest::class])]
    public function the_payload_never_has_the_text_of_the_writer_or_the_summary_of_the_model(string $event): void
    {
        $supportRequest = SupportRequest::factory()->create(['body' => self::Body]);
        $triage = SupportRequestTriage::factory()->safetyReport()->for($supportRequest)->create();

        $payload = (string) json_encode((new $event($triage))->broadcastWith());

        $this->assertStringNotContainsString('aggressive', $payload);
        $this->assertStringNotContainsString((string) $triage->summary, $payload);
    }
}
