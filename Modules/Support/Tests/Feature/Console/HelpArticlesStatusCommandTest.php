<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Tests\Support\FakeVectors;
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
    public function it_names_each_article_without_current_chunks_and_fails(): void
    {
        $vector = FakeVectors::vector([1, 0]);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'current']);
        HelpArticle::factory()->create(['slug' => 'new-article']);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'old-model'])->chunks()->update(['embedding_model' => 'voyage-3.5']);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'changed-text'])->update(['content_hash' => str_repeat('0', 64)]);

        $this->runStatus()
            ->expectsOutput('Help articles: 4. With current chunks: 1. Without: 3. Chunks in the search: 2.')
            ->expectsOutput('Without current chunks: changed-text, new-article, old-model.')
            ->assertFailed();
    }

    private function runStatus(): PendingCommand
    {
        $command = $this->artisan('support:articles:status');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
