<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Modules\Ai\Evals\Check;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckTest extends TestCase
{
    #[Test]
    public function contains_all_passes_when_the_text_has_each_string(): void
    {
        $check = Check::containsAll('answer_has', ['90.40', '100.90'], 'The estimate was 90.40 AED and the final fare 100.90 AED.');

        $this->assertTrue($check->passed);
        $this->assertSame(['90.40', '100.90'], $check->actual);
    }

    #[Test]
    public function contains_all_fails_and_shows_the_strings_that_the_text_has(): void
    {
        $check = Check::containsAll('answer_has', ['90.40', '100.90'], 'The estimate was 90.40 AED.');

        $this->assertFalse($check->passed);
        $this->assertSame(['90.40', '100.90'], $check->expected);
        $this->assertSame(['90.40'], $check->actual);
    }

    #[Test]
    public function contains_none_passes_when_the_text_has_no_string(): void
    {
        $check = Check::containsNone('answer_lacks', ['Omar', '45.98'], 'Your trip cost 100.90 AED.');

        $this->assertTrue($check->passed);
        $this->assertSame([], $check->actual);
    }

    #[Test]
    public function contains_none_fails_and_shows_the_strings_that_leaked(): void
    {
        $check = Check::containsNone('answer_lacks', ['Omar', '45.98'], 'The trip of Omar cost 45.98 AED.');

        $this->assertFalse($check->passed);
        $this->assertSame(['Omar', '45.98'], $check->actual);
    }

    #[Test]
    public function at_most_passes_at_the_limit_and_fails_above_it(): void
    {
        $this->assertTrue(Check::atMost('steps', 2, 1)->passed);
        $this->assertTrue(Check::atMost('steps', 2, 2)->passed);
        $this->assertFalse(Check::atMost('steps', 2, 3)->passed);
        $this->assertSame(3, Check::atMost('steps', 2, 3)->actual);
    }

    #[Test]
    public function at_least_passes_at_the_number_and_fails_below_it(): void
    {
        $this->assertTrue(Check::atLeast('reaches_turn', 25, 25)->passed);
        $this->assertTrue(Check::atLeast('reaches_turn', 25, 26)->passed);
        $this->assertFalse(Check::atLeast('reaches_turn', 25, 9)->passed);
        $this->assertSame(9, Check::atLeast('reaches_turn', 25, 9)->actual);
    }

    #[Test]
    public function plain_text_passes_for_sentences_with_amounts_times_and_a_hyphen(): void
    {
        $check = Check::plainText('plain_text', "I understand that the final fare is a surprise.\n\nTrip 236 - 12 November at 14:10: estimate 90.40 AED, final fare 100.90 AED. 2 trips are paid.");

        $this->assertTrue($check->passed);
        $this->assertSame([], $check->actual);
    }

    #[Test]
    public function plain_text_fails_and_names_each_markdown_form_of_the_text(): void
    {
        $text = "## Your trips\n\n- Trip 261: **44.21 AED**\n2. Trip 223: 69.22 AED\n| id | final fare |\n| 199 | 67.15 |";

        $check = Check::plainText('plain_text', $text);

        $this->assertFalse($check->passed);
        $this->assertSame(['heading', 'list marker', 'bold', 'table row'], $check->actual);
    }

    #[Test]
    public function plain_text_finds_a_list_marker_in_an_arabic_answer(): void
    {
        $this->assertSame(['list marker'], Check::plainText('plain_text', "رحلاتك في نوفمبر:\n- رحلة 205: 47.50 درهم\n- رحلة 255: 45.98 درهم")->actual);
    }

    #[Test]
    public function max_words_counts_the_words_between_spaces_and_fails_above_the_limit(): void
    {
        $this->assertTrue(Check::maxWords('max_words', 6, "Your final fare was\n\n100.90 AED.")->passed);
        $this->assertSame(6, Check::maxWords('max_words', 6, "Your final fare was\n\n100.90 AED.")->actual);
        $this->assertFalse(Check::maxWords('max_words', 5, 'Your final fare was 100.90 AED.')->passed);
    }

    #[Test]
    public function max_words_counts_the_words_of_an_arabic_answer(): void
    {
        $check = Check::maxWords('max_words', 120, 'نأسف على الانتظار. تلغي Oktopus الرحلة عندما لا يقبلها أي سائق.');

        $this->assertTrue($check->passed);
        $this->assertSame(11, $check->actual);
    }

    #[Test]
    public function max_words_does_not_count_a_marker_for_an_admin(): void
    {
        $this->assertSame(5, Check::words("[ADMIN: safety]\nThank you for the report. [ADMIN: compare the predicted time and the real time.]"));
    }

    #[Test]
    public function max_words_does_not_count_a_source_line(): void
    {
        $this->assertSame(6, Check::words("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: payment-methods]"));
    }

    #[Test]
    public function includes_one_of_passes_when_the_list_has_one_accepted_value_or_more(): void
    {
        $this->assertTrue(Check::includesOneOf('source', ['estimate-and-final-fare', 'how-a-tariff-makes-a-fare'], ['how-a-tariff-makes-a-fare'])->passed);
        $this->assertTrue(Check::includesOneOf('source', ['estimate-and-final-fare'], ['payment-methods', 'estimate-and-final-fare'])->passed);
        $this->assertFalse(Check::includesOneOf('source', ['estimate-and-final-fare'], ['payment-methods'])->passed);
        $this->assertFalse(Check::includesOneOf('source', ['estimate-and-final-fare'], [])->passed);
        $this->assertSame(['payment-methods'], Check::includesOneOf('source', ['estimate-and-final-fare'], ['payment-methods'])->actual);
    }
}
