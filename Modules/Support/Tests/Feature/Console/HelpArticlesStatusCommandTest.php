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
    public function with_a_current_vector_for_each_article_it_succeeds(): void
    {
        HelpArticle::factory()->withEmbedding(FakeVectors::vector([1, 0]))->count(2)->create();

        $this->runStatus()
            ->expectsOutput('Embedding model: voyage-4.')
            ->expectsOutput('Help articles: 2. With a current vector: 2. Without: 0.')
            ->assertSuccessful();
    }

    #[Test]
    public function it_names_each_article_that_is_not_in_the_search_and_fails(): void
    {
        $vector = FakeVectors::vector([1, 0]);
        HelpArticle::factory()->withEmbedding($vector)->create(['slug' => 'current']);
        HelpArticle::factory()->create(['slug' => 'new-article']);
        HelpArticle::factory()->withEmbedding($vector)->create(['slug' => 'old-model', 'embedding_model' => 'voyage-3.5']);

        $this->runStatus()
            ->expectsOutput('Help articles: 3. With a current vector: 1. Without: 2.')
            ->expectsOutput('Not in the search: new-article, old-model.')
            ->assertFailed();
    }

    private function runStatus(): PendingCommand
    {
        $command = $this->artisan('support:articles:status');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
