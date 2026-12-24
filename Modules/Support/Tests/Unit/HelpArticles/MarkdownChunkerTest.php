<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use InvalidArgumentException;
use Modules\Support\Data\ChunkData;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\ChunkerVersion;
use Modules\Support\HelpArticles\MarkdownChunker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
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
    #[TestWith([-1])]
    #[TestWith([11])]
    public function a_minimum_below_zero_or_above_the_maximum_is_refused(int $minTokens): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MarkdownChunker(10, $minTokens);
    }

    #[Test]
    public function a_small_section_joins_the_section_after_it_and_the_two_headings_stay(): void
    {
        $this->assertSame(
            ["## One\n\nShort.\n\n## Two\n\nA text that is long enough.", "## Three\n\nA text that is long enough too."],
            $this->chunks("## One\n\nShort.\n\n## Two\n\nA text that is long enough.\n\n## Three\n\nA text that is long enough too.", 100, 30),
        );
    }

    #[Test]
    public function the_last_section_joins_the_section_before_it_when_it_is_small(): void
    {
        $this->assertSame(["## One\n\nA text that is long enough.\n\n## Two\n\nShort."], $this->chunks("## One\n\nA text that is long enough.\n\n## Two\n\nShort.", 100, 30));
    }

    #[Test]
    public function small_sections_join_until_the_chunk_is_at_the_minimum(): void
    {
        $this->assertSame(["One.\n\n## A\n\nTwo.\n\n## B\n\nThree.", "## C\n\nA text that is long enough."], $this->chunks("One.\n\n## A\n\nTwo.\n\n## B\n\nThree.\n\n## C\n\nA text that is long enough.", 100, 25));
    }

    #[Test]
    public function a_small_section_stays_alone_when_the_two_are_above_the_maximum(): void
    {
        $this->assertSame(["## One\n\nShort.", "## Two\n\nA text that is long enough."], $this->chunks("## One\n\nShort.\n\n## Two\n\nA text that is long enough.", 40, 30));
    }

    #[Test]
    public function each_chunk_has_the_heading_the_anchor_and_the_position_of_the_section_where_it_starts(): void
    {
        $text = "Intro.\n\n## The **cost** of it\n\nFirst text.\n\nSecond text.\n\n## `After`\n\nThird text.";
        $sections = fn (int $maxTokens, int $minTokens): array => array_map(
            fn (ChunkData $chunk): array => [$chunk->section_position, $chunk->heading, $chunk->anchor],
            (new MarkdownChunker($maxTokens, $minTokens))->chunk($text),
        );

        $this->assertSame([[0, null, null], [1, 'The cost of it', 'the-cost-of-it'], [1, 'The cost of it', 'the-cost-of-it'], [2, 'After', 'after']], $sections(38, 0));
        $this->assertSame([[0, null, null], [2, 'After', 'after']], $sections(75, 10));
    }

    #[Test]
    public function the_container_gives_the_chunker_with_the_two_sizes_of_the_configuration(): void
    {
        config(['support.articles.chunks.max_tokens' => 250, 'support.articles.chunks.min_tokens' => 40]);

        $this->assertSame(['chunker' => 'markdown', 'max_tokens' => 250, 'min_tokens' => 40], app(Chunker::class)->settings());
        $this->assertSame('chunker=markdown max_tokens=250 min_tokens=40', ChunkerVersion::current());
    }

    /**
     * @return list<string>
     */
    private function chunks(string $text, int $maxTokens, int $minTokens = 0): array
    {
        $chunks = (new MarkdownChunker($maxTokens, $minTokens))->chunk($text);
        $this->assertSame($chunks === [] ? [] : range(0, count($chunks) - 1), array_map(fn (ChunkData $chunk): int => $chunk->position, $chunks));

        return array_map(fn (ChunkData $chunk): string => $chunk->content, $chunks);
    }
}
