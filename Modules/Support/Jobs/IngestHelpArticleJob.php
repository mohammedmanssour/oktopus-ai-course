<?php

namespace Modules\Support\Jobs;

use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Actions\IngestHelpArticle;
use Modules\Support\Models\HelpArticle;
use Throwable;

/**
 * The ingestion of one help article, on the AI queue (ADR 0037). The command support:articles:import dispatches one
 * job for each article that has no current chunks, so an import does not wait for a provider, and a provider that
 * is down does not stop an import.
 *
 * One article is one job. The jobs of an import run in parallel on the workers of the AI queue. Each one retries
 * alone and fails alone: one article with an error does not hold the others.
 *
 * - The job is unique for its article: a second dispatch while the first job waits or runs is dropped. The job
 *   reads the article when it runs, so it also takes a text that changed after its dispatch.
 * - The job waits its turn at the rate limit `help-article-ingestion` (SupportServiceProvider). After an import,
 *   many jobs start at the same moment, and the limit of the embedding provider counts the requests of one
 *   minute. A job above the limit goes back to the queue with no request.
 * - It obeys the rules of a queued AI run (ADR 0017). An error of the AI provider gets three more tries, after 30,
 *   120, and 600 seconds. Each other error fails the job at once.
 * - A wait at the rate limit is not a failed try. So the job counts its exceptions (`maxExceptions`) and not its
 *   tries, and retryUntil() gives it a last moment. The queue counts each return of the job, so after a wait at
 *   the rate limit the delay of a retry can be longer than the list of backoff() says.
 * - An article that was deleted before the job ran needs no ingestion: the job ends.
 *
 * Each try is safe to run again (ADR 0040): the chunks change in one transaction, and a try after a failed write reads
 * its vectors from the cache.
 *
 * The record of a failure is the table: an article with no current chunks is in support:articles:status. failed()
 * writes a log line with the article.
 */
class IngestHelpArticleJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable,
        InteractsWithQueue;

    /** The name of the rate limit of the ingestion jobs. */
    public const string RateLimit = 'help-article-ingestion';

    public string $connection = AiQueue::Connection;

    public string $queue = AiQueue::Queue;

    /** One exception, and three more after an error of the AI provider. */
    public int $maxExceptions = 4;

    /** The seconds that the worker gives one try: below the retry_after of 150 seconds of the AI connection. */
    public int $timeout = 120;

    /** The seconds that the job stays unique: the time that retryUntil() gives it. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $helpArticleId) {}

    public function uniqueId(): string
    {
        return (string) $this->helpArticleId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RateLimited(self::RateLimit)];
    }

    /**
     * The delays after an error of the AI provider.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    /**
     * The last moment of a try: above the four tries with their delays, with time for the waits at the rate limit.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds($this->uniqueFor);
    }

    public function handle(): void
    {
        $article = HelpArticle::query()->find($this->helpArticleId);

        if ($article === null) {
            return;
        }

        try {
            IngestHelpArticle::make()->handle($article);
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            // The queue releases the job, and a worker tries again after the delay of backoff().
            throw $exception;
        } catch (Throwable $exception) {
            $this->fail($exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('The ingestion of a help article failed on the queue. The search still reads its old chunks, if it has some.', [
            'help_article_id' => $this->helpArticleId,
            'slug' => HelpArticle::query()->whereKey($this->helpArticleId)->value('slug'),
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
