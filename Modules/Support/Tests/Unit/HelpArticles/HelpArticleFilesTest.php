<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\HelpArticleFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The help article files of the Support module. A file that is not valid stops the import of a deploy, so this
 * test finds it before the merge.
 */
class HelpArticleFilesTest extends TestCase
{
    #[Test]
    public function each_file_has_a_valid_front_matter_a_title_and_a_body(): void
    {
        $files = $this->files();

        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $this->assertNotSame('', $file->title, "{$file->slug} has no title.");
            $this->assertGreaterThan(100, str_word_count($file->body), "{$file->slug} has a body of 100 words or fewer.");
        }
    }

    #[Test]
    public function each_audience_has_its_articles(): void
    {
        $counts = array_count_values(array_map(fn (HelpArticleFile $file): string => $file->audience->value, $this->files()));

        $this->assertSame([
            HelpArticleAudience::Rider->value => 16,
            HelpArticleAudience::Driver->value => 10,
            HelpArticleAudience::AllUsers->value => 4,
            HelpArticleAudience::Admin->value => 6,
        ], array_merge(array_fill_keys(array_column(HelpArticleAudience::cases(), 'value'), 0), $counts));
    }

    #[Test]
    public function each_title_is_different(): void
    {
        $titles = array_map(fn (HelpArticleFile $file): string => $file->title, $this->files());

        $this->assertSame($titles, array_unique($titles));
    }

    /**
     * @return list<HelpArticleFile>
     */
    private function files(): array
    {
        $paths = glob(module_path('Support', HelpArticleFile::Directory).'/*.md') ?: [];

        return array_map(fn (string $path): HelpArticleFile => HelpArticleFile::fromPath($path), $paths);
    }
}
