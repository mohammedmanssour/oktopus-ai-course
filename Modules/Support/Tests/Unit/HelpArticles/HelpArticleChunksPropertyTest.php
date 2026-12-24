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

    /**
     * A search result opens an article at the anchor of a section, so two sections of one article with the same heading
     * would open the first one.
     */
    #[Test]
    #[DataProvider('articles')]
    public function each_section_of_an_article_has_its_own_anchor(string $path): void
    {
        $chunks = (new MarkdownChunker(400))->chunk(CleanText::clean(HelpArticleFile::fromPath($path)->body));
        $anchors = [];

        foreach ($chunks as $chunk) {
            $this->assertSame($chunk->heading === null, $chunk->anchor === null, "The heading \"{$chunk->heading}\" gives no anchor.");
            $anchors[$chunk->section_position] = $chunk->anchor;
        }

        $this->assertSame($anchors, array_unique($anchors));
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
