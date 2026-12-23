<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\AnswerSources;
use Modules\Support\Models\HelpArticle;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sources of an answer: each marker is removed from the text, and a source is a help article that the reader can
 * open (ADR 0035).
 */
class AnswerSourcesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods', 'title' => 'Add a card and select your default card']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(['slug' => 'unpaid-trip-policy', 'title' => 'The policy for an unpaid trip']);
    }

    #[Test]
    public function one_marker_on_the_last_line_is_one_source_with_its_title_and_the_text_has_no_marker(): void
    {
        $sources = AnswerSources::read("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]", Channel::UserApp);

        $this->assertSame('Open the trip, and tap Pay.', $sources->text);
        $this->assertSame([['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip']], array_map(fn ($source): array => $source->toArray(), $sources->sources));
        $this->assertSame([], $sources->unknown);
    }

    #[Test]
    public function two_markers_are_two_sources_in_the_sequence_of_the_text_and_a_repeated_marker_is_one(): void
    {
        $sources = AnswerSources::read("Add a card, then pay.\n[SOURCE: payment-methods]\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: payment-methods]", Channel::UserApp);

        $this->assertSame('Add a card, then pay.', $sources->text);
        $this->assertSame(['payment-methods', 'pay-an-unpaid-trip'], array_column(array_map(fn ($source): array => $source->toArray(), $sources->sources), 'slug'));
    }

    #[Test]
    public function a_text_with_no_marker_has_no_source_and_makes_no_query(): void
    {
        DB::enableQueryLog();

        $sources = AnswerSources::read('You had 4 trips in October.', Channel::UserApp);

        $this->assertSame('You had 4 trips in October.', $sources->text);
        $this->assertSame([], $sources->sources);
        $this->assertSame([], DB::getQueryLog());
    }

    #[Test]
    public function a_marker_in_the_middle_of_the_text_is_removed_and_is_a_source(): void
    {
        $sources = AnswerSources::read("Open the trip, and tap Pay. [SOURCE: pay-an-unpaid-trip]\n\nThe trip is then paid.", Channel::UserApp);

        $this->assertSame("Open the trip, and tap Pay.\n\nThe trip is then paid.", $sources->text);
        $this->assertCount(1, $sources->sources);
    }

    #[Test]
    public function a_marker_that_the_output_limit_cut_is_removed_and_names_no_source(): void
    {
        foreach (['[SOURCE: pay-an-un', '[SOURCE:', '[SOU', '['] as $cut) {
            $sources = AnswerSources::read("Open the trip, and tap Pay.\n{$cut}", Channel::UserApp);

            $this->assertSame('Open the trip, and tap Pay.', $sources->text, $cut);
            $this->assertSame([], $sources->sources, $cut);
            $this->assertSame([], $sources->unknown, $cut);
        }
    }

    #[Test]
    public function a_slug_that_no_article_has_is_unknown_and_is_not_a_source(): void
    {
        $sources = AnswerSources::read("Tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: pay-with-cash]", Channel::UserApp);

        $this->assertSame('Tap Pay.', $sources->text);
        $this->assertCount(1, $sources->sources);
        $this->assertSame(['pay-with-cash'], $sources->unknown);
    }

    #[Test]
    public function an_admin_policy_is_not_a_source_in_the_user_app_and_is_a_source_in_the_admin_panel(): void
    {
        $text = "An admin looks at the trip.\n[SOURCE: unpaid-trip-policy]";

        $this->assertSame([], AnswerSources::read($text, Channel::UserApp)->sources);
        $this->assertSame(['unpaid-trip-policy'], AnswerSources::read($text, Channel::UserApp)->unknown);
        $this->assertSame('The policy for an unpaid trip', AnswerSources::read($text, Channel::AdminPanel)->sources[0]->title);
    }

    #[Test]
    public function a_marker_in_lower_case_or_with_a_slug_in_upper_case_is_read(): void
    {
        $sources = AnswerSources::read("Tap Pay.\n[source: Pay-An-Unpaid-Trip ]", Channel::UserApp);

        $this->assertSame('Tap Pay.', $sources->text);
        $this->assertSame('pay-an-unpaid-trip', $sources->sources[0]->slug);
    }

    #[Test]
    public function a_value_that_is_not_a_slug_is_unknown_and_is_removed_from_the_text(): void
    {
        $sources = AnswerSources::read("Tap Pay.\n[SOURCE: the help article about payments]", Channel::UserApp);

        $this->assertSame('Tap Pay.', $sources->text);
        $this->assertSame(['the help article about payments'], $sources->unknown);
    }

    #[Test]
    public function the_sources_of_several_texts_are_read_with_one_query(): void
    {
        DB::enableQueryLog();

        $read = AnswerSources::readAll(["One.\n[SOURCE: pay-an-unpaid-trip]", 'Two.', "Three.\n[SOURCE: payment-methods]"], Channel::UserApp);

        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(['One.', 'Two.', 'Three.'], array_map(fn (AnswerSources $sources): string => $sources->text, $read));
        $this->assertSame([1, 0, 1], array_map(fn (AnswerSources $sources): int => count($sources->sources), $read));
    }
}
