<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Jobs\IngestHelpArticleJob;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IngestHelpArticlesCommandTest extends TestCase
{
    use RefreshDatabase;

    private int $requests = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Embeddings::fake(function (EmbeddingsPrompt $prompt): array {
            $this->requests++;

            return array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs);
        });
    }

    #[Test]
    public function with_no_argument_it_ingests_each_article_without_current_chunks_and_prints_one_line_for_each(): void
    {
        HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create(['slug' => 'current']);
        HelpArticle::factory()->create(['slug' => 'new-article']);
        HelpArticle::factory()->create(['slug' => 'second-new-article', 'body' => str_repeat('Open the trip in the app. ', 60)]);

        $this->ingest()
            ->expectsOutputToContain('new-article                                     1 chunks    0 kept    1 embedded       0 tokens')
            ->expectsOutputToContain('second-new-article                              2 chunks    0 kept    2 embedded       0 tokens')
            ->doesntExpectOutputToContain('current  ')
            ->expectsOutputToContain('Help articles ingested: 2. Chunks: 3. Kept: 0. Embedded: 3. Requests: 2. Tokens: 0. Cost: $0.000000. Time:')
            ->assertSuccessful();

        $this->assertSame(2, $this->requests);
        $this->assertSame(3, HelpArticle::query()->withCurrentChunks()->count());
    }

    #[Test]
    public function with_current_chunks_for_each_article_it_makes_no_request(): void
    {
        HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create();

        $this->ingest()
            ->expectsOutput('Each help article has current chunks. No request was made.')
            ->assertSuccessful();

        $this->assertSame(0, $this->requests);
    }

    #[Test]
    public function with_a_slug_it_ingests_that_article_also_when_its_chunks_are_current(): void
    {
        HelpArticle::factory()->withChunk(FakeVectors::vector([0, 1]))->create(['slug' => 'refund-policy']);
        HelpArticle::factory()->create(['slug' => 'new-article']);

        $this->ingest(['slug' => 'refund-policy'])
            ->expectsOutputToContain('Help articles ingested: 1. Chunks: 1. Kept: 0. Embedded: 1. Requests: 1.')
            ->assertSuccessful();

        $this->assertEqualsWithDelta(FakeVectors::vector([1, 0]), HelpArticleChunk::query()->sole()->embedding, 1e-6);
    }

    #[Test]
    public function with_all_it_ingests_each_article_again_and_a_run_with_no_change_makes_no_request(): void
    {
        HelpArticle::factory()->create(['body' => 'Open the trip.']);
        HelpArticle::factory()->create(['body' => 'Select a card.']);

        $this->ingest()->expectsOutputToContain('Chunks: 2. Kept: 0. Embedded: 2. Requests: 2.')->assertSuccessful();
        $this->ingest(['--all' => true])->expectsOutputToContain('Help articles ingested: 2. Chunks: 2. Kept: 2. Embedded: 0. Requests: 0.')->assertSuccessful();

        $this->assertSame(2, $this->requests);
    }

    #[Test]
    public function with_queue_it_dispatches_one_job_for_each_article_and_makes_no_request(): void
    {
        Queue::fake();
        HelpArticle::factory()->count(2)->create();
        HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create();

        $this->ingest(['--queue' => true])
            ->expectsOutput('Ingestion jobs on the AI queue: 2. Read the progress with support:articles:status.')
            ->assertSuccessful();

        Queue::assertPushed(IngestHelpArticleJob::class, 2);
        $this->assertSame(0, $this->requests);
    }

    #[Test]
    public function an_unknown_slug_and_a_slug_with_all_fail_before_a_request(): void
    {
        $this->ingest(['slug' => 'no-such-article'])->expectsOutput('No help article has the slug no-such-article.')->assertFailed();
        $this->ingest(['slug' => 'refund-policy', '--all' => true])->expectsOutput('Give a slug or --all, not the two.')->assertFailed();

        $this->assertSame(0, $this->requests);
    }

    #[Test]
    public function an_error_of_the_ai_provider_fails_the_command_and_keeps_the_articles_before_it(): void
    {
        HelpArticle::factory()->create(['slug' => 'a-first-article', 'body' => 'Open the trip.']);
        HelpArticle::factory()->create(['slug' => 'b-second-article', 'body' => 'Select a card.']);
        Embeddings::fake(function (EmbeddingsPrompt $prompt): array {
            if (++$this->requests === 2) {
                throw ProviderOverloadedException::forProvider('voyageai');
            }

            return array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs);
        });

        $this->ingest()
            ->expectsOutputToContain('The embedding request of b-second-article failed:')
            ->expectsOutput('The 1 articles before it have their chunks. Run the command again for the rest.')
            ->assertFailed();

        $this->assertSame(['a-first-article'], HelpArticle::query()->withCurrentChunks()->pluck('slug')->all());
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function ingest(array $parameters = []): PendingCommand
    {
        $command = $this->artisan('support:articles:ingest', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
