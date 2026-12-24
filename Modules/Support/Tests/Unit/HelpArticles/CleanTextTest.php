<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Illuminate\Support\Facades\File;
use Modules\Support\HelpArticles\CleanText;
use Modules\Support\HelpArticles\HelpArticleFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CleanTextTest extends TestCase
{
    #[Test]
    public function each_character_gets_one_unicode_form(): void
    {
        $this->assertSame("Caf\u{00E9}", CleanText::clean("Cafe\u{0301}"));
    }

    #[Test]
    public function each_line_end_becomes_a_line_feed(): void
    {
        $this->assertSame("One.\nTwo.\nThree.", CleanText::clean("One.\r\nTwo.\rThree."));
    }

    #[Test]
    public function an_html_comment_is_removed_also_when_it_has_more_than_one_line(): void
    {
        $this->assertSame("Pay the trip.\n\nSelect a card.", CleanText::clean("Pay the trip.\n<!-- TODO: check\nthe new price -->\n\nSelect a card.<!-- old -->"));
    }

    #[Test]
    public function a_character_that_cannot_be_seen_is_removed(): void
    {
        $this->assertSame('Pay the trip.', CleanText::clean("\u{FEFF}Pay\u{200B} the\u{00AD} tr\u{2060}ip.\u{0007}"));
    }

    #[Test]
    public function the_joiners_of_arabic_and_of_emoji_stay(): void
    {
        $this->assertSame("می\u{200C}خواهم", CleanText::clean("می\u{200C}خواهم"));
        $this->assertSame("\u{1F468}\u{200D}\u{1F469}", CleanText::clean("\u{1F468}\u{200D}\u{1F469}"));
    }

    #[Test]
    public function a_no_break_space_becomes_a_space_and_a_tab_stays(): void
    {
        $this->assertSame("12.00 AED\tfor each trip", CleanText::clean("12.00\u{00A0}AED\tfor\u{202F}each trip"));
    }

    #[Test]
    public function no_line_ends_with_a_space_and_one_empty_line_is_between_two_blocks(): void
    {
        $this->assertSame("## The cost\n\nA cancellation costs nothing.", CleanText::clean("\n\n## The cost  \n\n\n\nA cancellation costs nothing.\t\n\n"));
    }

    #[Test]
    public function the_markdown_of_a_table_and_of_a_list_stays(): void
    {
        $text = "| From | Each minute |\n|---|---|\n| 1 August 2026 | 0.40 AED |\n\n1. Open the trip.\n2. Tap **Pay**.\n\n- A card\n- Cash";

        $this->assertSame($text, CleanText::clean($text));
    }

    #[Test]
    public function a_clean_text_comes_back_the_same(): void
    {
        $once = CleanText::clean("Pay\u{200B} the trip.  \r\n\r\n\r\n<!-- note -->Select a card.");

        $this->assertSame($once, CleanText::clean($once));
    }

    #[Test]
    public function each_help_article_of_oktopus_needs_no_change(): void
    {
        foreach (File::glob(module_path('Support', HelpArticleFile::Directory.'/*.md')) as $path) {
            $body = HelpArticleFile::fromPath($path)->body;

            $this->assertSame($body, CleanText::clean($body), basename($path));
        }
    }
}
