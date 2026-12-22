<?php

namespace Modules\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Actions\LoadConversation;
use Modules\Support\Actions\SummarizeConversation;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Throwable;

/**
 * Makes the conversation summary after a turn of the chat, on the AI queue (ADR 0023, ADR 0026). Nobody reads the
 * summary live, so the request of the turn does not wait for it. StreamQuestion dispatches the job after each turn,
 * and the job asks SummarizeConversation::isDue() with the stored history: below the threshold, it makes no request.
 *
 * The job is unique for each conversation: a second dispatch while the first job waits or runs is dropped, so two
 * jobs never write two summaries of the same turns. A turn that starts before the summary is stored runs with the
 * first stage of compaction, and the context limit stays the guard.
 *
 * It obeys the rules of a queued AI run (ADR 0017). An error of the AI provider gets two more tries, after 30 and
 * 120 seconds. Each other error fails the job at once. A summary that fails stores nothing, and the conversation
 * continues: the next turn dispatches the job again. So failed() writes a log line with the conversation and the
 * class of the exception, and no other record. The summary is a cost of Oktopus, not of the budget of the user.
 */
class SummarizeConversationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable,
        InteractsWithQueue;

    public string $connection = AiQueue::Connection;

    public string $queue = AiQueue::Queue;

    /** One try, and two more after an error of the AI provider. */
    public int $tries = 3;

    /** The seconds that the worker gives one try: one request of the summary agent, 20 seconds at most. */
    public int $timeout = 60;

    /** The seconds that the job stays unique: above the tries and their delays. */
    public int $uniqueFor = 600;

    public function __construct(public readonly string $conversationId) {}

    public function uniqueId(): string
    {
        return $this->conversationId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(): void
    {
        // The job has no request and no user: the background entry reads the conversation by its id (ADR 0027).
        $stored = LoadConversation::make()->findForBackground($this->conversationId);

        // The conversation was deleted after the dispatch: nothing to summarize.
        if ($stored === null) {
            return;
        }

        $conversation = LoadConversation::make()->handle($stored);

        if (! SummarizeConversation::isDue($stored->user, $stored->channel, $conversation)) {
            return;
        }

        try {
            SummarizeConversation::make()->handle($conversation);
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            // The queue releases the job, and a worker tries again after the delay of backoff().
            throw $exception;
        } catch (Throwable $exception) {
            $this->fail($exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('The conversation summary failed on the queue. The conversation continues without it.', [
            'conversation_id' => $this->conversationId,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
