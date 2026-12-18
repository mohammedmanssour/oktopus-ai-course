<?php

namespace Modules\Support\Listeners;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Actions\StoreFailedTriage;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Events\SupportRequestBroadcast;
use Modules\Support\Events\SupportRequestCreated;
use Modules\Support\Events\SupportRequestNeedsAHuman;
use Modules\Support\Events\UrgentSupportRequest;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Throwable;

/**
 * Writes the triage of a new support request, on the AI queue (TriageSupportRequest). Nobody waits for this run,
 * so nobody sees it fail. The listener decides what a failure leaves, and who learns about it (ADR 0017).
 *
 * An error of the AI provider is temporary, so the job tries again: 4 tries, with a delay of 30, 120, and 600
 * seconds between them. An outage of 12 minutes costs nothing: the AI provider bills no request that it refused.
 * Each other error fails the job at once: time does not correct a defect, and a second try can pay again.
 * An answer that is not valid is not an error of the job: the action makes its one retry and stores a failed triage.
 *
 * After the last try, failed() stores a failed triage with the reason, so the list of the admin shows it first.
 * Then the admins get a broadcast, for a failed triage and for the priority urgent. The broadcast is
 * information: when Reverb is down, the error is reported, and the stored triage is still the record.
 *
 * It is safe to run two times: a support request that has a triage gets no second one.
 *
 * It runs after the commit: a worker never reads a support request that a transaction rolled back.
 */
class TriageNewSupportRequest implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    public string $connection = AiQueue::Connection;

    public string $queue = AiQueue::Queue;

    /** One try, and three more after an error of the AI provider. */
    public int $tries = 4;

    /**
     * The seconds that the worker gives one try. A triage is two requests of 20 seconds at most
     * (TriageSupportRequest::MaxAttempts and the timeout of the agent), and it has no tools.
     */
    public int $timeout = 60;

    /**
     * The seconds before the second, the third, and the fourth try. A short outage ends before the second try.
     * The sum, 750 seconds, is the longest time that a safety report waits before an admin gets a broadcast.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(SupportRequestCreated $event): void
    {
        if ($event->supportRequest->triages()->exists()) {
            return;
        }

        try {
            $triage = TriageSupportRequest::make()->handle($event->supportRequest);
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            // The queue releases the job, and a worker tries again after the delay of backoff().
            throw $exception;
        } catch (Throwable $exception) {
            $this->fail($exception);

            return;
        }

        if ($triage->status === TriageStatus::Failed) {
            $this->tellTheAdmins(new SupportRequestNeedsAHuman($triage));
        } elseif ($triage->priority === SupportRequestPriority::Urgent) {
            $this->tellTheAdmins(new UrgentSupportRequest($triage));
        }
    }

    /**
     * The job failed: the last try got an error of the AI provider, an error failed the job at once, or the
     * worker stopped each try. The queue calls it one time, outside a try.
     */
    public function failed(SupportRequestCreated $event, Throwable $exception): void
    {
        if ($event->supportRequest->triages()->exists()) {
            return;
        }

        $reason = TriageFailureReason::fromException($exception);
        $usedEachTry = $reason === TriageFailureReason::ProviderError || $exception instanceof MaxAttemptsExceededException;

        $triage = StoreFailedTriage::make()->handle($event->supportRequest, $reason, $usedEachTry ? $this->tries : 1);

        $this->tellTheAdmins(new SupportRequestNeedsAHuman($triage));
    }

    /**
     * Broadcasts the event to the admins. A broadcast that fails must not fail the job: the triage is stored.
     */
    private function tellTheAdmins(SupportRequestBroadcast $event): void
    {
        try {
            event($event);
        } catch (BroadcastException $exception) {
            report($exception);
        }
    }
}
