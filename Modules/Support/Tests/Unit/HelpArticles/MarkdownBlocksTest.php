<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Modules\Support\Enums\MarkdownBlockType;
use Modules\Support\HelpArticles\MarkdownBlock;
use Modules\Support\HelpArticles\MarkdownBlocks;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MarkdownBlocksTest extends TestCase
{
    #[Test]
    public function each_block_has_its_type_and_the_text_of_the_author(): void
    {
        $text = "Intro.\n\n## Pay\n\n1. Open the trip.\n2. Tap Pay.\n\n| Code | Meaning |\n|---|---|\n| a | b |\n\n```\n# no heading\n```\n\n> A quote.";

        $blocks = MarkdownBlocks::of($text);

        $this->assertSame([
            MarkdownBlockType::Text, MarkdownBlockType::Heading, MarkdownBlockType::List, MarkdownBlockType::Table, MarkdownBlockType::Code, MarkdownBlockType::Text,
        ], array_map(fn (MarkdownBlock $block): MarkdownBlockType => $block->type, $blocks));
        $this->assertSame($text, implode("\n\n", array_map(fn (MarkdownBlock $block): string => $block->text, $blocks)));
    }

    #[Test]
    public function a_table_has_its_header_and_its_rows_also_with_a_bar_inside_a_cell(): void
    {
        $table = MarkdownBlocks::of("| Code | Meaning |\n|---|---|\n| `a\\|b` | One. |\n| c | Two. |")[0];

        $this->assertSame("| Code | Meaning |\n|---|---|", $table->header);
        $this->assertSame(['| `a\\|b` | One. |', '| c | Two. |'], $table->parts);
    }

    #[Test]
    public function a_text_directly_above_a_table_is_its_own_block(): void
    {
        $blocks = MarkdownBlocks::of("The codes:\n| Code | Meaning |\n|---|---|\n| a | b |");

        $this->assertSame(['The codes:', "| Code | Meaning |\n|---|---|\n| a | b |"], array_map(fn (MarkdownBlock $block): string => $block->text, $blocks));
        $this->assertSame("\n", $blocks[1]->gap);
    }

    #[Test]
    public function the_items_of_a_list_are_the_text_of_the_list_and_an_item_keeps_the_list_inside_it(): void
    {
        $text = "1. One.\n   - Inside.\n\n   More.\n2. Two.";

        $list = MarkdownBlocks::of($text)[0];

        $this->assertSame(["1. One.\n   - Inside.\n\n   More.", '2. Two.'], $list->parts);
        $this->assertSame($text, implode("\n", $list->parts));
    }

    #[Test]
    public function a_line_that_the_parser_puts_in_no_block_is_not_lost(): void
    {
        $blocks = MarkdownBlocks::of("Read [the policy].\n\n[the policy]: https://oktopus.test/policy\n\nEnd.");

        $this->assertSame(['Read [the policy].', '[the policy]: https://oktopus.test/policy', 'End.'], array_map(fn (MarkdownBlock $block): string => $block->text, $blocks));
    }

    #[Test]
    #[TestWith(['The usual codes are:', true])]
    #[TestWith(['**A short trip:**', true])]
    #[TestWith(['The usual codes are these.', false])]
    #[TestWith(['## The codes:', false])]
    public function a_text_that_ends_with_a_colon_introduces_the_next_block(string $text, bool $introduces): void
    {
        $this->assertSame($introduces, MarkdownBlocks::of($text)[0]->introducesTheNextBlock());
    }

    #[Test]
    public function an_empty_text_has_no_block(): void
    {
        $this->assertSame([], MarkdownBlocks::of(''));
    }
}
