<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\AnswerSources;
use Modules\Support\HelpArticles\TurnArticles;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sources of an answer and its refusal: each marker is removed from the text, a source is a help article that the
 * reader can open (ADR 0035) and that the turn retrieved, and a refusal has no source (ADR 0041).
 */
class AnswerSourcesTest extends TestCase
{
    use MakesHelpArticles,
        RefreshDatabase;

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
        $sources = AnswerSources::read("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]", Channel::UserApp, $this->turn());

        $this->assertSame('Open the trip, and tap Pay.', $sources->text);
        $this->assertSame([['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip', 'section' => null]], array_map(fn ($source): array => $source->toResponse(), $sources->sources));
        $this->assertSame([], $sources->unknown);
        $this->assertSame([], $sources->unretrieved);
        $this->assertFalse($sources->noAnswer);
    }

    #[Test]
    public function two_markers_are_two_sources_in_the_sequence_of_the_text_and_a_repeated_marker_is_one(): void
    {
        $sources = AnswerSources::read("Add a card, then pay.\n[SOURCE: payment-methods]\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: payment-methods]", Channel::UserApp, $this->turn());

        $this->assertSame('Add a card, then pay.', $sources->text);
        $this->assertSame(['payment-methods', 'pay-an-unpaid-trip'], array_map(fn ($source): string => $source->slug, $sources->sources));
        $this->assertSame(['payment-methods', 'pay-an-unpaid-trip'], $sources->named);
    }

    #[Test]
    public function a_text_with_no_marker_has_no_source_and_makes_no_query(): void
    {
        DB::enableQueryLog();

        $sources = AnswerSources::read('You had 4 trips in October.', Channel::UserApp, $this->turn());

        $this->assertSame('You had 4 trips in October.', $sources->text);
        $this->assertSame([], $sources->sources);
        $this->assertFalse($sources->noAnswer);
        $this->assertSame([], DB::getQueryLog());
    }

    #[Test]
    public function a_marker_in_the_middle_of_the_text_is_removed_and_is_a_source(): void
    {
        $sources = AnswerSources::read("Open the trip, and tap Pay. [SOURCE: pay-an-unpaid-trip]\n\nThe trip is then paid.", Channel::UserApp, $this->turn());

        $this->assertSame("Open the trip, and tap Pay.\n\nThe trip is then paid.", $sources->text);
        $this->assertCount(1, $sources->sources);
    }

    #[Test]
    public function a_marker_that_the_output_limit_cut_is_removed_and_names_no_source(): void
    {
        foreach (['[SOURCE: pay-an-un', '[SOURCE:', '[SOU', '['] as $cut) {
            $sources = AnswerSources::read("Open the trip, and tap Pay.\n{$cut}", Channel::UserApp, $this->turn());

            $this->assertSame('Open the trip, and tap Pay.', $sources->text, $cut);
            $this->assertSame([], $sources->sources, $cut);
            $this->assertSame([], $sources->unknown, $cut);
        }
    }

    #[Test]
    public function a_slug_that_no_article_has_is_unknown_and_is_not_a_source(): void
    {
        $sources = AnswerSources::read("Tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: pay-with-cash]", Channel::UserApp, $this->turn());

        $this->assertSame('Tap Pay.', $sources->text);
        $this->assertCount(1, $sources->sources);
        $this->assertSame(['pay-with-cash'], $sources->unknown);
        $this->assertSame([], $sources->unretrieved);
    }

    #[Test]
    public function an_admin_policy_is_not_a_source_in_the_user_app_and_is_a_source_in_the_admin_panel(): void
    {
        $text = "An admin looks at the trip.\n[SOURCE: unpaid-trip-policy]";
        $turn = $this->turn(['unpaid-trip-policy' => 'An admin decides.']);

        $this->assertSame([], AnswerSources::read($text, Channel::UserApp, $turn)->sources);
        $this->assertSame(['unpaid-trip-policy'], AnswerSources::read($text, Channel::UserApp, $turn)->unknown);
        $this->assertSame('The policy for an unpaid trip', AnswerSources::read($text, Channel::AdminPanel, $turn)->sources[0]->title);
    }

    #[Test]
    public function a_marker_in_lower_case_or_with_a_slug_in_upper_case_is_read(): void
    {
        $sources = AnswerSources::read("Tap Pay.\n[source: Pay-An-Unpaid-Trip ]", Channel::UserApp, $this->turn());

        $this->assertSame('Tap Pay.', $sources->text);
        $this->assertSame('pay-an-unpaid-trip', $sources->sources[0]->slug);
    }

    #[Test]
    public function a_value_that_is_not_a_slug_is_unknown_and_is_removed_from_the_text(): void
    {
        $sources = AnswerSources::read("Tap Pay.\n[SOURCE: the help article about payments]", Channel::UserApp, $this->turn());

        $this->assertSame('Tap Pay.', $sources->text);
        $this->assertSame(['the help article about payments'], $sources->unknown);
    }

    #[Test]
    public function the_sources_of_several_texts_are_read_with_one_query_and_each_text_has_its_own_turn(): void
    {
        DB::enableQueryLog();

        $read = AnswerSources::readAll(
            ["One.\n[SOURCE: pay-an-unpaid-trip]", 'Two.', "Three.\n[SOURCE: payment-methods]", "Four.\n[SOURCE: payment-methods]"],
            Channel::UserApp,
            [$this->turn(), $this->turn(), $this->turn(), $this->turn(['pay-an-unpaid-trip' => 'Tap Pay.'])],
        );

        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(['One.', 'Two.', 'Three.', 'Four.'], array_map(fn (AnswerSources $sources): string => $sources->text, $read));
        $this->assertSame([1, 0, 1, 0], array_map(fn (AnswerSources $sources): int => count($sources->sources), $read));
        $this->assertSame(['payment-methods'], $read[3]->unretrieved);
    }

    /**
     * The article exists and the rider can open it, but the model did not get its text in this turn. The app does not
     * show it: the model named it from an earlier turn, or from its memory.
     */
    #[Test]
    public function an_article_that_the_turn_did_not_retrieve_is_unretrieved_and_is_not_a_source(): void
    {
        $text = "Add a card, then pay.\n[SOURCE: payment-methods]\n[SOURCE: pay-an-unpaid-trip]";

        $sources = AnswerSources::read($text, Channel::UserApp, $this->turn(['pay-an-unpaid-trip' => 'Tap Pay.']));

        $this->assertSame(['pay-an-unpaid-trip'], array_map(fn ($source): string => $source->slug, $sources->sources));
        $this->assertSame(['payment-methods'], $sources->unretrieved);
        $this->assertSame([], $sources->unknown);
        $this->assertSame(['payment-methods', 'pay-an-unpaid-trip'], $sources->named);
    }

    #[Test]
    public function with_a_turn_that_has_no_article_no_source_is_shown(): void
    {
        $sources = AnswerSources::read("Tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: pay-with-cash]", Channel::UserApp, TurnArticles::none());

        $this->assertSame([], $sources->sources);
        $this->assertSame(['pay-an-unpaid-trip'], $sources->unretrieved);
        $this->assertSame(['pay-with-cash'], $sources->unknown);
    }

    #[Test]
    public function a_source_has_the_section_of_the_nearest_chunk_of_its_article_in_the_turn(): void
    {
        $turn = TurnArticles::ofRetrieved(RetrievedHelpArticlesData::fromArray(['chunks' => [
            $this->foundChunk('pay-an-unpaid-trip', 'Tap Pay.', position: 2, similarity: 0.61, heading: 'Pay in the app', section: 2),
            $this->foundChunk('payment-methods', 'Oktopus accepts cards.', similarity: 0.55),
            $this->foundChunk('pay-an-unpaid-trip', 'A trip is unpaid when a payment fails.', position: 0, similarity: 0.52, heading: 'What an unpaid trip is', section: 1),
        ]]));

        $sources = AnswerSources::read("Tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: payment-methods]", Channel::UserApp, $turn);

        $this->assertSame([
            ['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip', 'section' => ['heading' => 'Pay in the app', 'anchor' => 'pay-in-the-app']],
            ['slug' => 'payment-methods', 'title' => 'Add a card and select your default card', 'section' => null],
        ], array_map(fn ($source): array => $source->toResponse(), $sources->sources));
    }

    #[Test]
    public function the_marker_of_a_refusal_is_removed_and_the_answer_is_a_refusal(): void
    {
        foreach (["I do not have information about tips.\n[NO_ANSWER]", 'I do not have information about tips. [no_answer]', "[NO_ANSWER]\nI do not have information about tips."] as $text) {
            $sources = AnswerSources::read($text, Channel::UserApp, $this->turn());

            $this->assertSame('I do not have information about tips.', trim($sources->text), $text);
            $this->assertTrue($sources->noAnswer, $text);
            $this->assertSame([], $sources->sources, $text);
        }
    }

    /**
     * The instructions say that a refusal has no source line. An instruction is not a guarantee, so code has the
     * rule too: an article that does not answer the question is not the source of a refusal.
     */
    #[Test]
    public function a_refusal_has_no_source_also_when_the_model_named_an_article_of_the_turn(): void
    {
        $sources = AnswerSources::read("I do not have information about tips.\n[SOURCE: payment-methods]\n[SOURCE: pay-with-cash]\n[NO_ANSWER]", Channel::UserApp, $this->turn());

        $this->assertSame('I do not have information about tips.', $sources->text);
        $this->assertTrue($sources->noAnswer);
        $this->assertSame([], $sources->sources);
        $this->assertSame(['payment-methods', 'pay-with-cash'], $sources->named);
        $this->assertSame(['pay-with-cash'], $sources->unknown);
        $this->assertSame([], $sources->unretrieved);
    }

    /**
     * Code cannot know what the model started to write. A cut marker is removed, and the answer is not a refusal:
     * `is_complete` is false for such an answer, and the app shows it as partial.
     */
    #[Test]
    public function a_refusal_marker_that_the_output_limit_cut_is_removed_and_is_no_refusal(): void
    {
        foreach (['[NO_ANSWER', '[NO_ANS', '[NO_', '[N'] as $cut) {
            $sources = AnswerSources::read("I do not have information about tips.\n{$cut}", Channel::UserApp, $this->turn());

            $this->assertSame('I do not have information about tips.', $sources->text, $cut);
            $this->assertFalse($sources->noAnswer, $cut);
        }
    }

    #[Test]
    public function a_text_in_brackets_that_is_not_a_marker_stays_in_the_text(): void
    {
        $sources = AnswerSources::read('The app shows [No driver accepted] for this trip. [NO ANSWER]', Channel::UserApp, $this->turn());

        $this->assertSame('The app shows [No driver accepted] for this trip. [NO ANSWER]', $sources->text);
        $this->assertFalse($sources->noAnswer);
    }

    /**
     * A turn whose block has the two articles of the rider, or the given articles.
     *
     * @param  array<string, string>  $bodies  by slug
     */
    private function turn(array $bodies = ['pay-an-unpaid-trip' => 'Tap Pay.', 'payment-methods' => 'Oktopus accepts cards.']): TurnArticles
    {
        return TurnArticles::ofRetrieved($this->retrieved($bodies));
    }
}
