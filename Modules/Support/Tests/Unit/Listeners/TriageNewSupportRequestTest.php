<?php

namespace Modules\Support\Tests\Unit\Listeners;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Events\SupportRequestCreated;
use Modules\Support\Events\SupportRequestNeedsAHuman;
use Modules\Support\Events\UrgentSupportRequest;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Listeners\TriageNewSupportRequest;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use Modules\Support\Tests\Support\MakesTriages;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use Throwable;

class TriageNewSupportRequestTest extends TestCase
{
    use MakesTriages,
        RefreshDatabase;

    #[Test]
    public function a_new_support_request_puts_the_triage_on_the_ai_queue_after_the_commit(): void
    {
        Queue::fake();
        $supportRequest = SupportRequest::factory()->create();

        event(new SupportRequestCreated($supportRequest));

        $this->assertInstanceOf(ShouldQueueAfterCommit::class, new TriageNewSupportRequest);
        $this->assertSame(AiQueue::Connection, (new TriageNewSupportRequest)->connection);
        Queue::assertPushedOn(AiQueue::Queue, CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === TriageNewSupportRequest::class
            && $job->afterCommit === true
            && $job->data[0]->supportRequest->is($supportRequest));
        Queue::assertCount(1);
    }

    #[Test]
    public function the_job_has_four_tries_a_delay_that_grows_and_a_timeout_below_the_timeout_of_the_workers(): void
    {
        Queue::fake();

        event(new SupportRequestCreated(SupportRequest::factory()->create()));

        Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->tries === 4 && $job->timeout === 60);
        $this->assertSame([30, 120, 600], (new TriageNewSupportRequest)->backoff());
        $this->assertLessThan(config('horizon.defaults.supervisor-ai.timeout'), (new TriageNewSupportRequest)->timeout);
        $this->assertGreaterThan(TriageSupportRequest::MaxAttempts * 20, (new TriageNewSupportRequest)->timeout);
    }

    #[Test]
    public function the_worker_writes_the_triage_of_the_support_request(): void
    {
        Event::fake([UrgentSupportRequest::class, SupportRequestNeedsAHuman::class]);
        SupportRequestTriageAgent::fake([$this->fakeTriageResponse()]);
        $supportRequest = $this->fareSupportRequest();

        // The fast tests run the job in the call (the `sync` driver): the event runs the whole queued triage.
        event(new SupportRequestCreated($supportRequest));

        $triage = $supportRequest->latestTriage;
        $this->assertSame(TriageStatus::Completed, $triage?->status);
        $this->assertSame(SupportRequestPriority::Normal, $triage->priority);
        Event::assertNotDispatched(UrgentSupportRequest::class);
        Event::assertNotDispatched(SupportRequestNeedsAHuman::class);
    }

    #[Test]
    public function an_urgent_triage_tells_the_admins(): void
    {
        Event::fake([UrgentSupportRequest::class, SupportRequestNeedsAHuman::class]);
        $supportRequest = SupportRequest::factory()->create();
        $triage = SupportRequestTriage::factory()->safetyReport()->for($supportRequest)->make();
        TriageSupportRequest::mock()->shouldReceive('handle')->once()->andReturnUsing(fn (): SupportRequestTriage => tap($triage)->save());

        (new TriageNewSupportRequest)->handle(new SupportRequestCreated($supportRequest));

        Event::assertDispatched(UrgentSupportRequest::class, fn (UrgentSupportRequest $event): bool => $event->triage->is($triage));
        Event::assertNotDispatched(SupportRequestNeedsAHuman::class);
    }

    #[Test]
    public function a_failed_triage_of_the_action_tells_the_admins_and_does_not_fail_the_job(): void
    {
        Event::fake([UrgentSupportRequest::class, SupportRequestNeedsAHuman::class]);
        $supportRequest = SupportRequest::factory()->create();
        $triage = SupportRequestTriage::factory()->failed()->for($supportRequest)->make();
        TriageSupportRequest::mock()->shouldReceive('handle')->once()->andReturnUsing(fn (): SupportRequestTriage => tap($triage)->save());
        $listener = (new TriageNewSupportRequest)->withFakeQueueInteractions();

        $listener->handle(new SupportRequestCreated($supportRequest));

        $listener->assertNotFailed();
        Event::assertDispatched(SupportRequestNeedsAHuman::class, fn (SupportRequestNeedsAHuman $event): bool => $event->triage->is($triage));
        Event::assertNotDispatched(UrgentSupportRequest::class);
    }

    /**
     * @param  class-string<Throwable>  $exception
     */
    #[Test]
    #[TestWith([AiProviderUnavailableException::class])]
    #[TestWith([AiProviderTimeoutException::class])]
    public function an_error_of_the_ai_provider_is_thrown_again_so_the_queue_tries_again(string $exception): void
    {
        Event::fake([SupportRequestNeedsAHuman::class]);
        TriageSupportRequest::mock()->shouldReceive('handle')->andThrow(new $exception);
        $listener = (new TriageNewSupportRequest)->withFakeQueueInteractions();

        try {
            $listener->handle(new SupportRequestCreated(SupportRequest::factory()->create()));
            $this->fail('The listener did not throw.');
        } catch (Throwable $thrown) {
            $this->assertInstanceOf($exception, $thrown);
        }

        $listener->assertNotFailed();
        $this->assertSame(0, SupportRequestTriage::query()->count());
        Event::assertNotDispatched(SupportRequestNeedsAHuman::class);
    }

    #[Test]
    public function each_other_error_fails_the_job_at_once_and_is_not_tried_again(): void
    {
        $defect = new LogicException('A defect.');
        TriageSupportRequest::mock()->shouldReceive('handle')->andThrow($defect);
        $listener = (new TriageNewSupportRequest)->withFakeQueueInteractions();

        $listener->handle(new SupportRequestCreated(SupportRequest::factory()->create()));

        $listener->assertFailedWith($defect);
    }

    #[Test]
    public function after_the_last_try_it_stores_a_failed_triage_with_the_reason_and_tells_the_admins(): void
    {
        Event::fake([SupportRequestNeedsAHuman::class]);
        $supportRequest = SupportRequest::factory()->create();

        (new TriageNewSupportRequest)->failed(new SupportRequestCreated($supportRequest), new AiProviderUnavailableException);

        $triage = $supportRequest->latestTriage;
        $this->assertSame(TriageStatus::Failed, $triage?->status);
        $this->assertSame(TriageFailureReason::ProviderError, $triage->failure_reason);
        $this->assertSame(4, $triage->attempts);
        $this->assertNull($triage->model);
        Event::assertDispatched(SupportRequestNeedsAHuman::class, fn (SupportRequestNeedsAHuman $event): bool => $event->triage->is($triage));
    }

    #[Test]
    public function a_defect_stores_the_reason_error_with_one_try_and_a_worker_that_stopped_each_try_with_four(): void
    {
        Event::fake([SupportRequestNeedsAHuman::class]);
        $defect = SupportRequest::factory()->create();
        $stopped = SupportRequest::factory()->create();

        (new TriageNewSupportRequest)->failed(new SupportRequestCreated($defect), new LogicException('A defect.'));
        (new TriageNewSupportRequest)->failed(new SupportRequestCreated($stopped), new MaxAttemptsExceededException);

        $this->assertSame([TriageFailureReason::Error, 1], [$defect->latestTriage?->failure_reason, $defect->latestTriage?->attempts]);
        $this->assertSame([TriageFailureReason::Error, 4], [$stopped->latestTriage?->failure_reason, $stopped->latestTriage?->attempts]);
    }

    #[Test]
    public function an_outage_ends_in_a_failed_triage_and_never_in_a_support_request_without_a_triage(): void
    {
        Event::fake([SupportRequestNeedsAHuman::class]);
        SupportRequestTriageAgent::fake(fn () => throw new AiProviderUnavailableException);
        $supportRequest = SupportRequest::factory()->create();

        try {
            // The `sync` driver has one try: the error of the job comes back here, after failed() ran.
            event(new SupportRequestCreated($supportRequest));
            $this->fail('The sync driver did not give the error of the job.');
        } catch (AiProviderUnavailableException) {
            $this->assertSame(0, SupportRequest::query()->doesntHave('triages')->count());
            $this->assertSame(TriageFailureReason::ProviderError, $supportRequest->latestTriage?->failure_reason);
            Event::assertDispatched(SupportRequestNeedsAHuman::class);
        }
    }

    #[Test]
    public function a_support_request_that_has_a_triage_gets_no_second_one(): void
    {
        Event::fake([UrgentSupportRequest::class, SupportRequestNeedsAHuman::class]);
        TriageSupportRequest::mock()->shouldNotReceive('handle');
        $supportRequest = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->safetyReport()->for($supportRequest)->create();

        (new TriageNewSupportRequest)->handle(new SupportRequestCreated($supportRequest));
        (new TriageNewSupportRequest)->failed(new SupportRequestCreated($supportRequest), new AiProviderUnavailableException);

        $this->assertSame(1, $supportRequest->triages()->count());
        Event::assertNotDispatched(UrgentSupportRequest::class);
        Event::assertNotDispatched(SupportRequestNeedsAHuman::class);
    }

    #[Test]
    public function a_broadcast_that_fails_is_reported_and_does_not_fail_the_job(): void
    {
        Exceptions::fake();
        Event::listen(UrgentSupportRequest::class, fn () => throw new BroadcastException('Pusher error: cURL error 6: Could not resolve host: reverb.'));
        $supportRequest = SupportRequest::factory()->create();
        TriageSupportRequest::mock()->shouldReceive('handle')->andReturn(SupportRequestTriage::factory()->safetyReport()->for($supportRequest)->create());
        SupportRequestTriage::query()->delete();
        $listener = (new TriageNewSupportRequest)->withFakeQueueInteractions();

        $listener->handle(new SupportRequestCreated($supportRequest));

        $listener->assertNotFailed();
        Exceptions::assertReported(BroadcastException::class);
    }
}
