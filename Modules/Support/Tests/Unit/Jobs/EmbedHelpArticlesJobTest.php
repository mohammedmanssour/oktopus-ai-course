<?php

namespace Modules\Support\Tests\Unit\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\AiQueue;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\EmbedHelpArticles;
use Modules\Support\Jobs\EmbedHelpArticlesJob;
use Modules\Support\Models\HelpArticle;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class EmbedHelpArticlesJobTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_runs_on_the_ai_queue_and_retries_by_the_rules_of_a_queued_ai_run(): void
    {
        $job = new EmbedHelpArticlesJob;

        $this->assertSame([AiQueue::Connection, AiQueue::Queue, 4, [30, 120, 600]], [$job->connection, $job->queue, $job->tries, $job->backoff()]);
        $this->assertLessThan(config('queue.connections.ai.retry_after'), $job->timeout);
        $this->assertGreaterThan(30 + 120 + 600 + 4 * $job->timeout, $job->uniqueFor);
    }

    #[Test]
    public function a_second_dispatch_while_the_first_job_waits_is_dropped(): void
    {
        Queue::fake();

        EmbedHelpArticlesJob::dispatch();
        EmbedHelpArticlesJob::dispatch();

        $this->assertInstanceOf(ShouldBeUnique::class, new EmbedHelpArticlesJob);
        Queue::assertPushed(EmbedHelpArticlesJob::class, 1);
    }

    #[Test]
    public function it_writes_the_vectors_of_the_articles_that_have_none(): void
    {
        $article = HelpArticle::factory()->create(['title' => 'Settle an unpaid trip']);
        FakeVectors::fake([$article->textToEmbed() => [1, 0]]);

        EmbedHelpArticlesJob::dispatch();

        $this->assertTrue($article->refresh()->hasCurrentEmbedding());
    }

    #[Test]
    public function an_error_of_the_ai_provider_goes_back_to_the_queue_and_the_last_failure_is_a_log_line_with_the_count(): void
    {
        HelpArticle::factory()->count(3)->create();
        Embeddings::fake(fn () => throw ProviderOverloadedException::forProvider('voyageai'));
        $log = Log::spy();

        try {
            (new EmbedHelpArticlesJob)->handle();
            $this->fail('The job did not throw.');
        } catch (AiProviderUnavailableException $exception) {
            (new EmbedHelpArticlesJob)->failed($exception);
        }

        $log->shouldHaveReceived('warning', ['The embedding of the help articles failed on the queue. The articles without a vector are not in the search.', [
            'articles_without_vector' => 3,
            'exception' => AiProviderUnavailableException::class,
        ]])->once();
    }

    #[Test]
    public function each_other_error_fails_the_job_at_once(): void
    {
        EmbedHelpArticles::mock()->shouldReceive('handle')->andThrow(new RuntimeException('A defect.'));
        $job = (new EmbedHelpArticlesJob)->withFakeQueueInteractions();

        $job->handle();

        $job->assertFailedWith(RuntimeException::class);
    }

    #[Test]
    public function an_article_above_the_maximum_input_is_a_warning_in_the_log(): void
    {
        config(['ai.providers.voyageai.models.embeddings.max_text_tokens' => 500]);
        HelpArticle::factory()->create(['slug' => 'long', 'body' => str_repeat('a', 500)]);
        $log = Log::spy();

        (new EmbedHelpArticlesJob)->handle();

        $log->shouldHaveReceived('warning', ['Help articles above the maximum input of the embedding model are not in the search.', [
            'articles' => ['long'],
        ]])->once();
    }
}
