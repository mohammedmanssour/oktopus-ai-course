<?php

namespace Modules\Support\Tests\Unit\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\AiQueue;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\IngestHelpArticle;
use Modules\Support\Jobs\IngestHelpArticleJob;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class IngestHelpArticleJobTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_runs_on_the_ai_queue_and_retries_by_the_rules_of_a_queued_ai_run(): void
    {
        $this->freezeTime();
        $job = new IngestHelpArticleJob(7);

        $this->assertSame([AiQueue::Connection, AiQueue::Queue, 4, [30, 120, 600]], [$job->connection, $job->queue, $job->maxExceptions, $job->backoff()]);
        $this->assertLessThan(config('queue.connections.ai.retry_after'), $job->timeout);
        $this->assertGreaterThan(30 + 120 + 600 + 4 * $job->timeout, $job->uniqueFor);
        $this->assertEquals(now()->addSeconds($job->uniqueFor), $job->retryUntil());
    }

    #[Test]
    public function a_wait_at_the_rate_limit_is_not_a_try_so_the_job_has_no_number_of_tries(): void
    {
        $this->assertFalse(property_exists(IngestHelpArticleJob::class, 'tries'));
    }

    #[Test]
    public function it_waits_its_turn_at_the_rate_limit_of_the_ingestion(): void
    {
        config(['support.articles.chunks.requests_per_minute' => 90]);

        $middleware = (new IngestHelpArticleJob(7))->middleware();
        $limit = RateLimiter::limiter(IngestHelpArticleJob::RateLimit)?->__invoke(new IngestHelpArticleJob(7));

        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(RateLimited::class, $middleware[0]);
        $this->assertSame([90, 60], [$limit->maxAttempts, $limit->decaySeconds]);
    }

    #[Test]
    public function a_job_above_the_rate_limit_makes_no_request(): void
    {
        config(['support.articles.chunks.requests_per_minute' => 1]);
        Embeddings::fake(fn (EmbeddingsPrompt $prompt): array => array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs));
        $first = HelpArticle::factory()->create();
        $second = HelpArticle::factory()->create();

        IngestHelpArticleJob::dispatch($first->id);
        IngestHelpArticleJob::dispatch($second->id);

        $this->assertSame([$first->id], HelpArticleChunk::query()->pluck('help_article_id')->all());
        Embeddings::assertGenerated(fn (): bool => true);
    }

    #[Test]
    public function the_job_is_unique_for_its_article(): void
    {
        Queue::fake();

        IngestHelpArticleJob::dispatch(7);
        IngestHelpArticleJob::dispatch(7);
        IngestHelpArticleJob::dispatch(8);

        $this->assertInstanceOf(ShouldBeUnique::class, new IngestHelpArticleJob(7));
        $this->assertSame('7', (new IngestHelpArticleJob(7))->uniqueId());
        Queue::assertPushed(IngestHelpArticleJob::class, 2);
    }

    #[Test]
    public function it_writes_the_chunks_of_its_article(): void
    {
        $article = HelpArticle::factory()->create(['body' => 'Open the trip in the app.']);
        $other = HelpArticle::factory()->create(['body' => 'Select a card.']);
        FakeVectors::fake(["Pay for an unpaid trip\n\nOpen the trip in the app." => [1, 0]]);

        IngestHelpArticleJob::dispatch($article->id);

        $this->assertSame(['Open the trip in the app.'], $article->chunks()->pluck('content')->all());
        $this->assertSame(0, $other->chunks()->count());
    }

    #[Test]
    public function it_reads_the_article_when_it_runs_so_it_takes_a_text_that_changed_after_the_dispatch(): void
    {
        $article = HelpArticle::factory()->create(['body' => 'Open the trip in the app.']);
        $job = new IngestHelpArticleJob($article->id);
        $article->update(['body' => 'Open the trip, and tap Pay.']);
        FakeVectors::fake(["Pay for an unpaid trip\n\nOpen the trip, and tap Pay." => [1, 0]]);

        $job->handle();

        $this->assertSame(['Open the trip, and tap Pay.'], $article->chunks()->pluck('content')->all());
    }

    #[Test]
    public function an_article_that_was_deleted_before_the_job_ran_ends_the_job_with_no_request(): void
    {
        Embeddings::fake()->preventStrayEmbeddings();

        (new IngestHelpArticleJob(404))->handle();

        Embeddings::assertNothingGenerated();
    }

    #[Test]
    public function an_error_of_the_ai_provider_goes_back_to_the_queue_and_the_last_failure_is_a_log_line_with_the_article(): void
    {
        $article = HelpArticle::factory()->create(['slug' => 'refund-policy']);
        Embeddings::fake(fn () => throw ProviderOverloadedException::forProvider('voyageai'));
        $log = Log::spy();

        try {
            (new IngestHelpArticleJob($article->id))->handle();
            $this->fail('The job did not throw.');
        } catch (AiProviderUnavailableException $exception) {
            (new IngestHelpArticleJob($article->id))->failed($exception);
        }

        $log->shouldHaveReceived('warning', ['The ingestion of a help article failed on the queue. The search still reads its old chunks, if it has some.', [
            'help_article_id' => $article->id,
            'slug' => 'refund-policy',
            'exception' => AiProviderUnavailableException::class,
        ]])->once();
    }

    #[Test]
    public function each_other_error_fails_the_job_at_once(): void
    {
        $article = HelpArticle::factory()->create();
        IngestHelpArticle::mock()->shouldReceive('handle')->andThrow(new RuntimeException('A bug.'));
        $job = (new IngestHelpArticleJob($article->id))->withFakeQueueInteractions();

        $job->handle();

        $job->assertFailedWith(RuntimeException::class);
        $job->assertNotReleased();
    }
}
