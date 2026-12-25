<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HelpArticlesStatusCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function with_current_chunks_for_each_article_it_succeeds(): void
    {
        HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->count(2)->create();

        $this->runStatus()
            ->expectsOutput('Embedding model: voyage-4.')
            ->expectsOutput('Help articles: 2. With current chunks: 2. Without: 0. Chunks in the search: 2.')
            ->assertSuccessful();
    }

    #[Test]
    public function it_names_each_article_without_current_chunks_with_its_age_and_succeeds_while_a_job_can_still_run(): void
    {
        $this->freezeTime();
        $vector = FakeVectors::vector([1, 0]);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'current']);
        HelpArticle::factory()->create(['slug' => 'new-article']);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'old-model'])->chunks()->update(['embedding_model' => 'voyage-3.5']);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'changed-text'])->update(['content_hash' => str_repeat('0', 64)]);

        $this->runStatus()
            ->expectsOutput('Help articles: 4. With current chunks: 1. Without: 3. Chunks in the search: 2.')
            ->expectsOutput('Without current chunks: changed-text (0 minutes), new-article (0 minutes), old-model (0 minutes).')
            ->assertSuccessful();
    }

    #[Test]
    public function it_names_an_article_whose_chunks_have_an_old_audience_with_the_two_audiences(): void
    {
        $vector = FakeVectors::vector([1, 0]);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'changed-text'])->update(['content_hash' => str_repeat('0', 64)]);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'ask-for-a-refund'])->update(['audience' => HelpArticleAudience::Admin, 'content_hash' => str_repeat('1', 64)]);

        $this->runStatus()
            ->expectsOutput('Chunks with an old audience: ask-for-a-refund (rider, now admin). Only an app that can read the two audiences finds them.')
            ->doesntExpectOutputToContain('changed-text (rider')
            ->assertSuccessful();
    }

    #[Test]
    public function above_the_maximum_age_it_fails_and_writes_a_warning_with_the_article(): void
    {
        config(['support.articles.chunks.max_stale_minutes' => 30]);
        $this->freezeTime();
        $article = HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create(['slug' => 'changed-text']);
        $article->update(['content_hash' => str_repeat('0', 64)]);
        $log = Log::spy();

        $this->travel(30)->minutes();
        $this->runStatus()->assertSuccessful();
        $this->travel(1)->minutes();
        $this->runStatus()
            ->expectsOutput('Above the maximum of 30 minutes: 1. Run support:articles:ingest.')
            ->assertFailed();

        $log->shouldHaveReceived('warning', ['Help articles wait too long for their new chunks. Run support:articles:ingest.', [
            'max_stale_minutes' => 30,
            'minutes_by_article' => ['changed-text' => 31],
        ]])->once();
    }

    #[Test]
    public function the_scheduler_runs_it_each_ten_minutes(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'support:articles:status'));

        $this->assertSame(['*/10 * * * *'], $events->pluck('expression')->values()->all());
    }

    private function runStatus(): PendingCommand
    {
        $command = $this->artisan('support:articles:status');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
