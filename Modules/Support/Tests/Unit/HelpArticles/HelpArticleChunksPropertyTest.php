<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Illuminate\Support\Facades\File;
use Modules\Support\HelpArticles\ChunkCuts;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\CleanText;
use Modules\Support\HelpArticles\FixedSizeChunker;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\HelpArticles\MarkdownChunker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The properties of the chunks, on each real help article. An article with a structure that the chunker does not
 * know fails here before the merge, and not in an answer to a rider.
 */
class HelpArticleChunksPropertyTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function articles(): array
    {
        $paths = glob(dirname(__DIR__, 3).'/'.HelpArticleFile::Directory.'/*.md') ?: [];

        return array_combine(array_map(fn (string $path): string => basename($path, '.md'), $paths), array_map(fn (string $path): array => [$path], $paths));
    }

    #[Test]
    #[DataProvider('articles')]
    public function the_chunks_hold_each_line_one_time_cut_no_table_and_no_list_and_are_below_the_maximum(string $path): void
    {
        $text = CleanText::clean(HelpArticleFile::fromPath($path)->body);
        $chunks = app(Chunker::class)->chunk($text);
        $contents = array_map(fn ($chunk): string => $chunk->content, $chunks);

        $this->assertSame(self::lines($text), self::lines(implode("\n", $contents)));

        $cuts = ChunkCuts::of($text, $chunks);
        $this->assertSame([0, 0], [$cuts->tables, $cuts->lists]);

        foreach ($contents as $content) {
            $this->assertLessThanOrEqual((int) config('support.articles.chunks.max_tokens'), MarkdownChunker::tokens($content));
            $this->assertDoesNotMatchRegularExpression('/\A(#{1,6} .*\s*)+\z/', $content, 'A chunk holds a heading only.');
        }
    }

    #[Test]
    public function the_count_of_the_cuts_finds_the_cuts_of_the_fixed_size_chunker(): void
    {
        $tables = 0;
        $lists = 0;

        foreach (File::glob(module_path('Support', HelpArticleFile::Directory.'/*.md')) as $path) {
            $text = CleanText::clean(HelpArticleFile::fromPath($path)->body);
            $cuts = ChunkCuts::of($text, (new FixedSizeChunker(1000, 200))->chunk($text));
            $tables += $cuts->tables;
            $lists += $cuts->lists;
        }

        $this->assertGreaterThan(0, $tables);
        $this->assertGreaterThan(0, $lists);
    }

    /**
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        return array_values(array_filter(explode("\n", $text), fn (string $line): bool => trim($line) !== ''));
    }
}
