<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Modules\Support\Data\ChunkData;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\FixedSizeChunker;
use Modules\Support\HelpArticles\HelpArticleFile;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FixedSizeChunkerTest extends TestCase
{
    #[Test]
    public function a_text_below_the_size_is_one_chunk(): void
    {
        $chunks = (new FixedSizeChunker(100, 20))->chunk("  Open the trip in the app, and tap Pay.\n");

        $this->assertSame([[0, 'Open the trip in the app, and tap Pay.']], self::pairs($chunks));
    }

    #[Test]
    public function a_text_with_no_content_gives_no_chunk(): void
    {
        $this->assertSame([], (new FixedSizeChunker(100, 20))->chunk(" \n\n "));
    }

    #[Test]
    public function each_chunk_has_the_size_at_most_and_no_chunk_cuts_a_word(): void
    {
        $text = 'one two three four five six seven eight nine ten eleven twelve';

        $chunks = (new FixedSizeChunker(20, 0))->chunk($text);

        $this->assertSame(['one two three four', 'five six seven', 'eight nine ten', 'eleven twelve'], array_column(self::pairs($chunks), 1));
        $this->assertSame([0, 1, 2, 3], array_column(self::pairs($chunks), 0));
    }

    #[Test]
    public function the_end_of_a_chunk_is_the_start_of_the_next_chunk(): void
    {
        $text = 'one two three four five six seven eight nine ten eleven twelve';

        $chunks = (new FixedSizeChunker(20, 10))->chunk($text);

        $this->assertSame(['one two three four', 'three four five six', 'five six seven eight', 'eight nine ten', 'nine ten eleven', 'ten eleven twelve'], array_column(self::pairs($chunks), 1));
    }

    #[Test]
    public function a_word_that_is_longer_than_a_chunk_is_cut_and_the_chunker_ends(): void
    {
        $chunks = (new FixedSizeChunker(10, 2))->chunk(str_repeat('a', 25));

        $this->assertSame(['aaaaaaaaaa', 'aaaaaaaaaa', 'aaaaaaaaa'], array_column(self::pairs($chunks), 1));
    }

    #[Test]
    public function it_counts_characters_and_not_bytes(): void
    {
        $chunks = (new FixedSizeChunker(12, 0))->chunk('ادفع الرحلة من التطبيق');

        $this->assertSame(['ادفع الرحلة', 'من التطبيق'], array_column(self::pairs($chunks), 1));
    }

    #[Test]
    public function the_chunks_of_each_help_article_hold_each_word_of_the_article_and_none_is_empty_or_too_long(): void
    {
        $chunker = new FixedSizeChunker(1000, 200);

        foreach (File::glob(module_path('Support', HelpArticleFile::Directory.'/*.md')) as $path) {
            $body = HelpArticleFile::fromPath($path)->body;
            $chunks = $chunker->chunk($body);
            $words = preg_split('/\s+/', $body, flags: PREG_SPLIT_NO_EMPTY) ?: [];
            $next = 0;

            foreach ($chunks as $index => $chunk) {
                $this->assertSame($index, $chunk->position);
                $this->assertNotSame('', $chunk->content);
                $this->assertLessThanOrEqual(1000, mb_strlen($chunk->content));

                $chunkWords = preg_split('/\s+/', $chunk->content, flags: PREG_SPLIT_NO_EMPTY) ?: [];
                $start = self::startOf($chunkWords, $words, $next);
                $this->assertNotNull($start, basename($path)." chunk {$index} starts after a gap, or is not a part of the article.");
                $next = $start + count($chunkWords);
            }

            $this->assertSame(count($words), $next, basename($path).' has words after its last chunk.');
        }
    }

    #[Test]
    #[TestWith([1, 0])]
    #[TestWith([100, -1])]
    #[TestWith([100, 51])]
    public function a_size_or_an_overlap_that_is_not_valid_is_refused(int $size, int $overlap): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FixedSizeChunker($size, $overlap);
    }

    #[Test]
    public function the_container_gives_the_chunker_with_the_settings_of_the_configuration(): void
    {
        config(['support.articles.chunks.size' => 600, 'support.articles.chunks.overlap' => 100]);

        $chunker = app(Chunker::class);

        $this->assertInstanceOf(FixedSizeChunker::class, $chunker);
        $this->assertSame(['chunker' => 'fixed-size', 'size' => 600, 'overlap' => 100], $chunker->settings());
    }

    /**
     * @param  list<ChunkData>  $chunks
     * @return list<array{int, string}>
     */
    private static function pairs(array $chunks): array
    {
        return array_map(fn (ChunkData $chunk): array => [$chunk->position, $chunk->content], $chunks);
    }

    /**
     * The first place at or before `$next` where the words of the chunk are in the words of the article. So the
     * chunk starts in the text that the chunks before it hold, or directly after it. Null: the chunk leaves a gap.
     *
     * @param  list<string>  $chunkWords
     * @param  list<string>  $words
     */
    private static function startOf(array $chunkWords, array $words, int $next): ?int
    {
        for ($start = $next; $start >= 0; $start--) {
            if (array_slice($words, $start, count($chunkWords)) === $chunkWords) {
                return $start;
            }
        }

        return null;
    }
}
