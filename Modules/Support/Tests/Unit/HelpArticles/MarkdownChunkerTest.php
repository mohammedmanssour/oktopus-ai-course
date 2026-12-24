<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use InvalidArgumentException;
use Modules\Support\Data\ChunkData;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\MarkdownChunker;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The estimate is one token for one character here, so a maximum in tokens is a count of characters.
 */
class MarkdownChunkerTest extends TestCase
{
    private const string HEADER = "| Code | Do |\n|---|---|";

    protected function setUp(): void
    {
        parent::setUp();

        config(['inspector.characters_per_token.text' => 1, 'inspector.estimate_margin' => 0]);
    }

    #[Test]
    public function a_heading_starts_a_chunk_and_the_text_before_the_first_heading_is_a_chunk(): void
    {
        $this->assertSame(['Intro.', "## One\n\nText one.", "## Two\n\nText two."], $this->chunks("Intro.\n\n## One\n\nText one.\n\n## Two\n\nText two.", 100));
    }

    #[Test]
    public function no_chunk_holds_a_heading_only(): void
    {
        $this->assertSame(["# One\n\n## Two\n\nText.\n\n## End"], $this->chunks("# One\n\n## Two\n\nText.\n\n## End", 100));
    }

    #[Test]
    public function a_section_above_the_maximum_is_divided_between_its_blocks_with_no_overlap(): void
    {
        $this->assertSame(["## One\n\nFirst text.", "Second text.\n\nThird."], $this->chunks("## One\n\nFirst text.\n\nSecond text.\n\nThird.", 22));
    }

    #[Test]
    public function a_table_that_fits_one_chunk_is_not_divided(): void
    {
        $table = self::HEADER."\n| a | Pay. |\n| b | Call. |";

        $this->assertSame(['Before the table.', $table], $this->chunks("Before the table.\n\n{$table}", 60));
    }

    #[Test]
    public function a_table_above_the_maximum_is_divided_between_rows_and_each_part_has_the_header(): void
    {
        $this->assertSame([
            self::HEADER."\n| a | Pay. |\n| b | Call. |",
            self::HEADER."\n| c | Wait. |",
        ], $this->chunks(self::HEADER."\n| a | Pay. |\n| b | Call. |\n| c | Wait. |", 52));
    }

    #[Test]
    public function the_text_that_introduces_a_table_stays_with_its_first_row_when_the_table_is_divided(): void
    {
        $this->assertSame([
            "The codes:\n\n".self::HEADER."\n| a | Pay. |",
            self::HEADER."\n| b | Call. |\n| c | Wait. |",
        ], $this->chunks("The codes:\n\n".self::HEADER."\n| a | Pay. |\n| b | Call. |\n| c | Wait. |", 54));
    }

    #[Test]
    public function a_row_above_the_maximum_stays_whole_with_its_header(): void
    {
        $row = '| a | '.str_repeat('Pay the trip. ', 5).'|';

        $this->assertSame([self::HEADER."\n".$row, self::HEADER."\n| b | Call. |"], $this->chunks(self::HEADER."\n{$row}\n| b | Call. |", 45));
    }

    #[Test]
    public function a_list_stays_with_the_sentence_that_starts_it(): void
    {
        $list = "Do this:\n\n1. Open the trip.\n2. Tap Pay.";

        $this->assertSame(['Some text before it.', $list], $this->chunks("Some text before it.\n\n{$list}", 45));
    }

    #[Test]
    public function a_list_above_the_maximum_is_divided_between_two_items(): void
    {
        $this->assertSame(["Do this:\n\n1. Open the trip.", "2. Tap Pay.\n3. Confirm."], $this->chunks("Do this:\n\n1. Open the trip.\n2. Tap Pay.\n3. Confirm.", 30));
    }

    #[Test]
    public function a_paragraph_above_the_maximum_is_divided_between_sentences_and_a_long_sentence_between_words(): void
    {
        $this->assertSame(['Open the trip.', 'Tap Pay. Wait.'], $this->chunks('Open the trip. Tap Pay. Wait.', 15));
        $this->assertSame(['one two', 'three', 'four'], $this->chunks('one two three four', 8));
    }

    #[Test]
    public function a_text_with_no_content_gives_no_chunk(): void
    {
        $this->assertSame([], $this->chunks(" \n\n ", 100));
    }

    #[Test]
    public function a_maximum_below_one_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MarkdownChunker(0);
    }

    #[Test]
    public function the_container_gives_the_chunker_with_the_maximum_of_the_configuration(): void
    {
        config(['support.articles.chunks.max_tokens' => 250]);

        $this->assertSame(['chunker' => 'markdown', 'max_tokens' => 250], app(Chunker::class)->settings());
    }

    /**
     * @return list<string>
     */
    private function chunks(string $text, int $maxTokens): array
    {
        $chunks = (new MarkdownChunker($maxTokens))->chunk($text);
        $this->assertSame($chunks === [] ? [] : range(0, count($chunks) - 1), array_map(fn (ChunkData $chunk): int => $chunk->position, $chunks));

        return array_map(fn (ChunkData $chunk): string => $chunk->content, $chunks);
    }
}
