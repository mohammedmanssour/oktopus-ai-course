<?php

namespace Modules\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Actions\EmbedHelpArticles;
use Modules\Support\Models\HelpArticle;
use Throwable;

/**
 * Writes the vectors of the help articles that have none, on the AI queue (ADR 0032). The command
 * support:articles:import dispatches it after an import, so a provider that is down does not stop an import.
 *
 * The job is unique: a second dispatch while the first job waits or runs is dropped. The first job reads the
 * articles when it runs, so it also sends an article that changed after its dispatch.
 *
 * It obeys the rules of a queued AI run (ADR 0017). An error of the AI provider gets three more tries, after 30,
 * 120, and 600 seconds, and each try sends only the articles that have no vector yet. Each other error fails the
 * job at once. The record of a failure is the table: each article with no current vector is out of the search,
 * and support:articles:status counts them. failed() writes a log line with that count.
 */
class EmbedHelpArticlesJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable,
        InteractsWithQueue;

    public string $connection = AiQueue::Connection;

    public string $queue = AiQueue::Queue;

    /** One try, and three more after an error of the AI provider. */
    public int $tries = 4;

    /** The seconds that the worker gives one try: below the retry_after of 150 seconds of the AI connection. */
    public int $timeout = 120;

    /** The seconds that the job stays unique: above the tries and their delays. */
    public int $uniqueFor = 1800;

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(): void
    {
        try {
            $result = EmbedHelpArticles::make()->handle();
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            // The queue releases the job, and a worker tries again after the delay of backoff().
            throw $exception;
        } catch (Throwable $exception) {
            $this->fail($exception);

            return;
        }

        if ($result->too_long !== []) {
            Log::warning('Help articles above the maximum input of the embedding model are not in the search.', [
                'articles' => $result->too_long,
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('The embedding of the help articles failed on the queue. The articles without a vector are not in the search.', [
            'articles_without_vector' => HelpArticle::query()->withoutCurrentEmbedding()->count(),
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
