<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Ai\Embeddings;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\FixedSizeChunker;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HelpArticleChunksCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.chunks.max_tokens' => 400, 'support.articles.chunks.min_tokens' => 0]);
        Embeddings::fake()->preventStrayEmbeddings();
        HelpArticle::factory()->create(['slug' => 'pay-an-unpaid-trip', 'body' => "Pay the trip.\n\n## Steps\n\n1. Open the trip.\n2. Tap <info>Pay</info>."]);
    }

    #[Test]
    public function it_prints_each_chunk_of_one_article_as_it_is_and_writes_nothing(): void
    {
        $this->assertSame(0, Artisan::call('support:articles:chunks', ['slug' => 'pay-an-unpaid-trip']));

        $output = Artisan::output();
        $this->assertStringContainsString('Chunker: {"chunker":"markdown","max_tokens":400,"min_tokens":0}', $output);
        $this->assertMatchesRegularExpression('/--- pay-an-unpaid-trip#0: \d+ estimated tokens\. Context header: Pay for an unpaid trip ---\nPay the trip\./', $output);
        $this->assertStringContainsString('Context header: Pay for an unpaid trip > Steps ---', $output);
        $this->assertStringContainsString("## Steps\n\n1. Open the trip.\n2. Tap <info>Pay</info>.", $output);
        $this->assertSame(0, HelpArticleChunk::query()->count());
    }

    #[Test]
    public function with_all_it_prints_one_line_for_each_article_and_counts_the_cuts(): void
    {
        $this->app->bind(Chunker::class, fn (): FixedSizeChunker => new FixedSizeChunker(45, 0));

        $this->assertSame(0, Artisan::call('support:articles:chunks', ['--all' => true]));

        $this->assertMatchesRegularExpression('/^pay-an-unpaid-trip +2 +\d+ +\d+ +0 +1$/m', Artisan::output());
    }

    #[Test]
    public function it_needs_a_slug_or_all_and_an_article_that_exists(): void
    {
        $this->assertSame(2, Artisan::call('support:articles:chunks'));
        $this->assertSame(2, Artisan::call('support:articles:chunks', ['slug' => 'pay-an-unpaid-trip', '--all' => true]));
        $this->assertSame(2, Artisan::call('support:articles:chunks', ['slug' => 'no-article']));
        $this->assertStringContainsString('No help article has the slug no-article.', Artisan::output());
    }
}
