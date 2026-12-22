<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\ImportHelpArticles;
use Modules\Support\Data\ImportedHelpArticlesData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Exceptions\HelpArticleFileNotValidException;
use Modules\Support\Models\HelpArticle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ImportHelpArticlesTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/help-articles-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function a_new_file_creates_an_article(): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip in the app.');

        $result = $this->import();

        $this->assertSame(['pay-an-unpaid-trip'], $result->created);
        $article = HelpArticle::query()->sole();
        $this->assertSame('pay-an-unpaid-trip', $article->slug);
        $this->assertSame('Pay for an unpaid trip', $article->title);
        $this->assertSame(HelpArticleAudience::Rider, $article->audience);
        $this->assertSame('Open the trip in the app.', $article->body);
        $this->assertSame(64, strlen($article->content_hash));
    }

    #[Test]
    public function a_changed_file_updates_its_article(): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip in the app.');
        $this->import();
        $before = HelpArticle::query()->sole();

        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip, and select a card.');
        $result = $this->import();

        $after = HelpArticle::query()->sole();
        $this->assertSame(['pay-an-unpaid-trip'], $result->changed);
        $this->assertSame($before->id, $after->id);
        $this->assertSame('Open the trip, and select a card.', $after->body);
        $this->assertNotSame($before->content_hash, $after->content_hash);
    }

    #[Test]
    public function a_changed_article_loses_its_vector_in_the_same_update(): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip in the app.');
        $this->import();
        $this->embedEachArticle();

        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip, and select a card.');
        $this->import();

        $article = HelpArticle::query()->sole();
        $this->assertNull($article->embedding);
        $this->assertNull($article->embedding_model);
        $this->assertNull($article->embedded_hash);
        $this->assertNull($article->embedded_at);
        $this->assertFalse($article->hasCurrentEmbedding());
    }

    #[Test]
    public function an_article_that_did_not_change_keeps_its_vector(): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip in the app.');
        $this->write('cancel-a-trip', 'Cancel a trip as a rider', 'rider', 'Open the trip, and select Cancel.');
        $this->import();
        $this->embedEachArticle();

        $this->write('cancel-a-trip', 'Cancel a trip as a rider', 'rider', 'Open the trip, and select Cancel trip.');
        $this->import();

        $this->assertSame(['pay-an-unpaid-trip'], HelpArticle::query()->searchable()->pluck('slug')->all());
        $this->assertSame(['cancel-a-trip'], HelpArticle::query()->withoutCurrentEmbedding()->pluck('slug')->all());
    }

    #[Test]
    public function a_new_audience_is_a_change(): void
    {
        $this->write('report-a-safety-problem', 'Report a safety problem', 'rider', 'Send a support request.');
        $this->import();

        $this->write('report-a-safety-problem', 'Report a safety problem', 'all_users', 'Send a support request.');
        $result = $this->import();

        $this->assertSame(['report-a-safety-problem'], $result->changed);
        $this->assertSame(HelpArticleAudience::AllUsers, HelpArticle::query()->sole()->audience);
    }

    #[Test]
    public function a_file_that_did_not_change_writes_nothing(): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip in the app.');
        $this->import();
        $this->travel(1)->hour();

        DB::enableQueryLog();
        $result = $this->import();
        $writes = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/^(insert|update|delete)/i', $query['query']) === 1);

        $this->assertSame(['pay-an-unpaid-trip'], $result->unchanged);
        $this->assertSame([], $result->created);
        $this->assertSame([], $result->changed);
        $this->assertSame([], $result->deleted);
        $this->assertCount(0, $writes);
        $this->assertTrue(HelpArticle::query()->sole()->updated_at?->lt(now()));
    }

    #[Test]
    public function a_removed_file_deletes_its_article(): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip in the app.');
        $this->write('things-left-in-a-car', 'Things left in a car', 'rider', 'Send a support request.');
        $this->import();

        File::delete("{$this->directory}/things-left-in-a-car.md");
        $result = $this->import();

        $this->assertSame(['things-left-in-a-car'], $result->deleted);
        $this->assertSame(['pay-an-unpaid-trip'], HelpArticle::query()->pluck('slug')->all());
    }

    #[Test]
    public function it_reads_only_the_markdown_files_of_the_folder(): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip in the app.');
        File::put("{$this->directory}/notes.txt", 'Not an article.');

        $result = $this->import();

        $this->assertSame(1, $result->files());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function filesThatAreNotValid(): array
    {
        return [
            'no front matter' => ["Open the trip in the app.\n", 'does not start with a front matter'],
            'no audience' => ["---\ntitle: Pay for an unpaid trip\n---\n\nOpen the trip.\n", 'must have exactly two keys'],
            'an unknown audience' => ["---\ntitle: Pay for an unpaid trip\naudience: everyone\n---\n\nOpen the trip.\n", 'an audience that is not one of: rider, driver, all_users, admin'],
            'an empty title' => ["---\ntitle: ''\naudience: rider\n---\n\nOpen the trip.\n", 'has no title'],
            'a third key' => ["---\ntitle: Pay for an unpaid trip\naudience: rider\nowner: finance\n---\n\nOpen the trip.\n", 'must have exactly two keys'],
            'no body' => ["---\ntitle: Pay for an unpaid trip\naudience: rider\n---\n\n", 'has no body'],
            'YAML that is not valid' => ["---\ntitle: [Pay\naudience: rider\n---\n\nOpen the trip.\n", 'is not valid YAML'],
        ];
    }

    #[Test]
    #[DataProvider('filesThatAreNotValid')]
    public function a_file_that_is_not_valid_stops_the_import_before_any_write(string $content, string $message): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'Open the trip in the app.');
        $this->import();
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', 'A changed body.');
        $this->write('a-new-article', 'A new article', 'rider', 'A new body.');
        File::put("{$this->directory}/z-not-valid.md", $content);

        try {
            $this->import();
            $this->fail('The import did not stop.');
        } catch (HelpArticleFileNotValidException $exception) {
            $this->assertStringContainsString('z-not-valid.md', $exception->getMessage());
            $this->assertStringContainsString($message, $exception->getMessage());
        }

        $this->assertSame(['pay-an-unpaid-trip'], HelpArticle::query()->pluck('slug')->all());
        $this->assertSame('Open the trip in the app.', HelpArticle::query()->sole()->body);
    }

    #[Test]
    public function a_file_name_that_is_not_a_slug_stops_the_import(): void
    {
        File::put("{$this->directory}/Pay Unpaid Trip.md", "---\ntitle: Pay\naudience: rider\n---\n\nOpen the trip.\n");

        $this->expectException(HelpArticleFileNotValidException::class);
        $this->expectExceptionMessage('The file name Pay Unpaid Trip.md is not a slug with .md');

        $this->import();
    }

    #[Test]
    public function a_folder_with_no_file_deletes_nothing(): void
    {
        HelpArticle::factory()->create();

        $this->expectException(HelpArticleFileNotValidException::class);
        $this->expectExceptionMessage('has no help article file. The import deletes nothing.');

        try {
            $this->import();
        } finally {
            $this->assertSame(1, HelpArticle::query()->count());
        }
    }

    #[Test]
    public function windows_line_ends_give_the_same_article(): void
    {
        $this->write('pay-an-unpaid-trip', 'Pay for an unpaid trip', 'rider', "Open the trip.\n\nSelect a card.");
        $this->import();

        $content = (string) file_get_contents("{$this->directory}/pay-an-unpaid-trip.md");
        File::put("{$this->directory}/pay-an-unpaid-trip.md", str_replace("\n", "\r\n", $content));
        $result = $this->import();

        $this->assertSame(['pay-an-unpaid-trip'], $result->unchanged);
    }

    private function write(string $slug, string $title, string $audience, string $body): void
    {
        File::put("{$this->directory}/{$slug}.md", "---\ntitle: {$title}\naudience: {$audience}\n---\n\n{$body}\n");
    }

    private function embedEachArticle(): void
    {
        foreach (HelpArticle::query()->get() as $article) {
            $article->update([
                'embedding' => FakeVectors::vector([1, 0]),
                'embedding_model' => 'voyage-4',
                'embedded_hash' => $article->content_hash,
                'embedded_at' => now(),
            ]);
        }

        $this->assertSame(HelpArticle::query()->count(), HelpArticle::query()->searchable()->count());
    }

    private function import(): ImportedHelpArticlesData
    {
        return ImportHelpArticles::make()->handle($this->directory);
    }
}
