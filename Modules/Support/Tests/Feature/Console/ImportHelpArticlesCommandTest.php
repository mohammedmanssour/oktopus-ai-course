<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\ImportHelpArticles;
use Modules\Support\Data\ImportedHelpArticlesData;
use Modules\Support\Exceptions\HelpArticleFileNotValidException;
use Modules\Support\Jobs\EmbedHelpArticlesJob;
use Modules\Support\Models\HelpArticle;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ImportHelpArticlesCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    #[Test]
    public function it_imports_the_files_of_the_support_module_and_prints_the_counts(): void
    {
        $this->import()
            ->expectsOutput('Help article files: 36. Created: 36. Changed: 0. The same: 0. Deleted: 0.')
            ->assertSuccessful();

        $this->assertSame(36, HelpArticle::query()->count());

        $this->import()
            ->expectsOutput('Help article files: 36. Created: 0. Changed: 0. The same: 36. Deleted: 0.')
            ->assertSuccessful();
    }

    #[Test]
    public function it_dispatches_the_embedding_job_when_an_article_has_no_current_vector(): void
    {
        $this->import()
            ->expectsOutput('Help articles without a current vector: 36. The embedding job is on the AI queue.')
            ->assertSuccessful();

        Queue::assertPushed(EmbedHelpArticlesJob::class, 1);
    }

    #[Test]
    public function it_dispatches_no_job_when_each_article_has_a_current_vector(): void
    {
        HelpArticle::factory()->withEmbedding(FakeVectors::vector([1, 0]))->create();
        ImportHelpArticles::mock()->shouldReceive('handle')->andReturn(ImportedHelpArticlesData::fromArray(['unchanged' => ['pay-an-unpaid-trip']]));

        $this->import()
            ->doesntExpectOutputToContain('without a current vector')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    #[Test]
    public function it_names_the_changed_and_the_deleted_articles(): void
    {
        ImportHelpArticles::mock()->shouldReceive('handle')->andReturn(ImportedHelpArticlesData::fromArray([
            'created' => [],
            'changed' => ['pay-an-unpaid-trip'],
            'unchanged' => ['request-a-trip'],
            'deleted' => ['things-left-in-a-car', 'old-tariff'],
        ]));

        $this->import()
            ->expectsOutput('Help article files: 2. Created: 0. Changed: 1. The same: 1. Deleted: 2.')
            ->expectsOutput('Changed: pay-an-unpaid-trip.')
            ->expectsOutput('Deleted: things-left-in-a-car, old-tariff.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_file_that_is_not_valid_fails_the_command(): void
    {
        ImportHelpArticles::mock()->shouldReceive('handle')->andThrow(new HelpArticleFileNotValidException('The file x.md has no body.'));

        $this->import()
            ->expectsOutput('The file x.md has no body.')
            ->expectsOutput('The import changed nothing.')
            ->assertFailed();
    }

    private function import(): PendingCommand
    {
        $command = $this->artisan('support:articles:import');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
