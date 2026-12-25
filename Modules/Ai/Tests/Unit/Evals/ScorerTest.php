<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Modules\Ai\Evals\Score;
use Modules\Ai\Evals\Scorers\AtLeast;
use Modules\Ai\Evals\Scorers\AtMost;
use Modules\Ai\Evals\Scorers\ContainsAll;
use Modules\Ai\Evals\Scorers\ContainsNone;
use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\ExactMatch;
use Modules\Ai\Evals\Scorers\IncludesOneOf;
use Modules\Ai\Evals\Scorers\IsEmpty;
use Modules\Ai\Evals\Scorers\MaxWords;
use Modules\Ai\Evals\Scorers\PlainText;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ScorerTest extends TestCase
{
    #[Test]
    public function a_score_has_the_name_of_the_field_the_expected_value_the_output_and_the_result(): void
    {
        $score = ExactMatch::field('priority')->score(['priority' => 'normal', 'language' => 'ar'], ['priority' => 'high']);

        $this->assertNotNull($score);
        $this->assertSame('priority', $score->name);
        $this->assertSame('high', $score->expected);
        $this->assertSame('normal', $score->output);
        $this->assertFalse($score->passed);
    }

    #[Test]
    public function the_name_of_a_scorer_is_the_name_of_its_field(): void
    {
        $this->assertSame('priority', ExactMatch::field('priority')->name());
        $this->assertSame('amounts', Equals::field('amounts')->name());
    }

    #[Test]
    public function a_field_without_an_expected_value_is_not_scored(): void
    {
        $this->assertNull(ExactMatch::field('language')->score(['language' => 'ar'], ['priority' => 'high']));
    }

    #[Test]
    public function a_field_that_the_output_does_not_have_is_not_scored(): void
    {
        $this->assertNull(ExactMatch::field('priority')->score(['language' => 'ar'], ['priority' => 'high']));
    }

    #[Test]
    public function an_expected_null_is_an_expected_value(): void
    {
        $score = ExactMatch::field('currency')->score(['currency' => null], ['currency' => null]);

        $this->assertNotNull($score);
        $this->assertTrue($score->passed);
    }

    #[Test]
    public function exact_match_is_correct_only_with_the_same_type_and_the_same_value(): void
    {
        $this->assertTrue($this->exactMatch(false, false));
        $this->assertFalse($this->exactMatch(false, 'false'));
        $this->assertFalse($this->exactMatch('high', 'normal'));
        $this->assertTrue($this->exactMatch([9040, 10090], [9040, 10090]));
        $this->assertFalse($this->exactMatch([9040, 10090], [10090, 9040]));
    }

    #[Test]
    public function equals_compares_the_values_of_a_list_in_any_order_and_a_repeated_value_counts(): void
    {
        $this->assertTrue($this->equals([9040, 10090], [10090, 9040]));
        $this->assertTrue($this->equals([], []));
        $this->assertFalse($this->equals([4830], [4830, 4830]));
        $this->assertFalse($this->equals([9040], []));
    }

    #[Test]
    public function equals_compares_each_other_value_as_exact_match_does(): void
    {
        $this->assertTrue($this->equals('high', 'high'));
        $this->assertFalse($this->equals(false, 'false'));
        $this->assertTrue($this->equals(['min' => 1, 'max' => 2], ['min' => 1, 'max' => 2]));
        $this->assertFalse($this->equals(['min' => 1, 'max' => 2], ['max' => 2, 'min' => 1]));
        $this->assertFalse($this->equals([1, 2], ['a' => 1, 'b' => 2]));
    }

    #[Test]
    public function a_scorer_reads_the_key_that_in_names_and_keeps_the_name_of_its_field(): void
    {
        $scorer = ContainsAll::field('answer_has')->in('text');

        $score = $scorer->score(['text' => 'The final fare is 100.90 AED.', 'answer_has' => 'no'], ['answer_has' => ['100.90']]);

        $this->assertNotNull($score);
        $this->assertSame('answer_has', $score->name);
        $this->assertSame('answer_has', $scorer->name());
        $this->assertTrue($score->passed);
        $this->assertNull($scorer->score(['answer_has' => 'The final fare is 100.90 AED.'], ['answer_has' => ['100.90']]));
    }

    #[Test]
    public function contains_all_passes_when_the_text_has_each_string(): void
    {
        $score = ContainsAll::field('answer_has')->score(['answer_has' => 'The estimate was 90.40 AED and the final fare 100.90 AED.'], ['answer_has' => ['90.40', '100.90']]);

        $this->assertNotNull($score);
        $this->assertTrue($score->passed);
        $this->assertSame(['90.40', '100.90'], $score->output);
    }

    #[Test]
    public function contains_all_fails_and_shows_the_strings_that_the_text_has(): void
    {
        $score = ContainsAll::field('answer_has')->score(['answer_has' => 'The estimate was 90.40 AED.'], ['answer_has' => ['90.40', '100.90']]);

        $this->assertNotNull($score);
        $this->assertFalse($score->passed);
        $this->assertSame(['90.40', '100.90'], $score->expected);
        $this->assertSame(['90.40'], $score->output);
    }

    #[Test]
    public function contains_none_passes_when_the_text_has_no_string(): void
    {
        $score = ContainsNone::field('answer_lacks')->score(['answer_lacks' => 'Your trip cost 100.90 AED.'], ['answer_lacks' => ['Omar', '45.98']]);

        $this->assertNotNull($score);
        $this->assertTrue($score->passed);
        $this->assertSame([], $score->output);
    }

    #[Test]
    public function contains_none_fails_and_shows_the_strings_that_leaked(): void
    {
        $score = ContainsNone::field('answer_lacks')->score(['answer_lacks' => 'The trip of Omar cost 45.98 AED.'], ['answer_lacks' => ['Omar', '45.98']]);

        $this->assertNotNull($score);
        $this->assertFalse($score->passed);
        $this->assertSame(['Omar', '45.98'], $score->output);
    }

    #[Test]
    public function at_most_passes_at_the_limit_and_fails_above_it(): void
    {
        $this->assertTrue(AtMost::field('steps')->score(['steps' => 1], ['steps' => 2])?->passed);
        $this->assertTrue(AtMost::field('steps')->score(['steps' => 2], ['steps' => 2])?->passed);

        $above = AtMost::field('steps')->score(['steps' => 3], ['steps' => 2]);

        $this->assertNotNull($above);
        $this->assertFalse($above->passed);
        $this->assertSame(3, $above->output);
    }

    #[Test]
    public function at_least_passes_at_the_number_and_fails_below_it(): void
    {
        $this->assertTrue(AtLeast::field('reaches_turn')->score(['reaches_turn' => 25], ['reaches_turn' => 25])?->passed);
        $this->assertTrue(AtLeast::field('reaches_turn')->score(['reaches_turn' => 26], ['reaches_turn' => 25])?->passed);

        $below = AtLeast::field('reaches_turn')->score(['reaches_turn' => 9], ['reaches_turn' => 25]);

        $this->assertNotNull($below);
        $this->assertFalse($below->passed);
        $this->assertSame(9, $below->output);
    }

    #[Test]
    public function plain_text_passes_for_sentences_with_amounts_times_and_a_hyphen(): void
    {
        $score = PlainText::field('plain_text')->score(['plain_text' => "I understand that the final fare is a surprise.\n\nTrip 236 - 12 November at 14:10: estimate 90.40 AED, final fare 100.90 AED. 2 trips are paid."], ['plain_text' => true]);

        $this->assertNotNull($score);
        $this->assertTrue($score->passed);
        $this->assertSame([], $score->expected);
        $this->assertSame([], $score->output);
    }

    #[Test]
    public function plain_text_fails_and_names_each_markdown_form_of_the_text(): void
    {
        $text = "## Your trips\n\n- Trip 261: **44.21 AED**\n2. Trip 223: 69.22 AED\n| id | final fare |\n| 199 | 67.15 |";

        $score = PlainText::field('plain_text')->score(['plain_text' => $text], ['plain_text' => true]);

        $this->assertNotNull($score);
        $this->assertFalse($score->passed);
        $this->assertSame(['heading', 'list marker', 'bold', 'table row'], $score->output);
    }

    #[Test]
    public function plain_text_finds_a_list_marker_in_an_arabic_answer(): void
    {
        $this->assertSame(['list marker'], PlainText::field('plain_text')->score(['plain_text' => "رحلاتك في نوفمبر:\n- رحلة 205: 47.50 درهم\n- رحلة 255: 45.98 درهم"], ['plain_text' => true])?->output);
    }

    #[Test]
    public function max_words_counts_the_words_between_spaces_and_fails_above_the_limit(): void
    {
        $atLimit = MaxWords::field('max_words')->score(['max_words' => "Your final fare was\n\n100.90 AED."], ['max_words' => 6]);

        $this->assertNotNull($atLimit);
        $this->assertTrue($atLimit->passed);
        $this->assertSame(6, $atLimit->output);
        $this->assertFalse(MaxWords::field('max_words')->score(['max_words' => 'Your final fare was 100.90 AED.'], ['max_words' => 5])?->passed);
    }

    #[Test]
    public function max_words_counts_the_words_of_an_arabic_answer(): void
    {
        $score = MaxWords::field('max_words')->score(['max_words' => 'نأسف على الانتظار. تلغي Oktopus الرحلة عندما لا يقبلها أي سائق.'], ['max_words' => 120]);

        $this->assertNotNull($score);
        $this->assertTrue($score->passed);
        $this->assertSame(11, $score->output);
    }

    #[Test]
    public function max_words_does_not_count_a_marker_for_an_admin(): void
    {
        $this->assertSame(5, MaxWords::words("[ADMIN: safety]\nThank you for the report. [ADMIN: compare the predicted time and the real time.]"));
    }

    #[Test]
    public function max_words_does_not_count_a_source_line(): void
    {
        $this->assertSame(6, MaxWords::words("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: payment-methods]"));
    }

    #[Test]
    public function includes_one_of_passes_when_the_list_has_one_accepted_value_or_more(): void
    {
        $this->assertTrue($this->includesOneOf(['estimate-and-final-fare', 'how-a-tariff-makes-a-fare'], ['how-a-tariff-makes-a-fare'])?->passed);
        $this->assertTrue($this->includesOneOf(['estimate-and-final-fare'], ['payment-methods', 'estimate-and-final-fare'])?->passed);
        $this->assertFalse($this->includesOneOf(['estimate-and-final-fare'], ['payment-methods'])?->passed);
        $this->assertFalse($this->includesOneOf(['estimate-and-final-fare'], [])?->passed);
        $this->assertSame(['payment-methods'], $this->includesOneOf(['estimate-and-final-fare'], ['payment-methods'])?->output);
    }

    #[Test]
    public function is_empty_passes_for_an_empty_list_and_keeps_the_list_of_a_failure(): void
    {
        $passed = IsEmpty::field('source_exists')->score(['source_exists' => []], ['source_exists' => true]);
        $failed = IsEmpty::field('source_exists')->score(['source_exists' => ['pay-with-cash']], ['source_exists' => true]);

        $this->assertTrue($passed?->passed);
        $this->assertFalse($failed?->passed);
        $this->assertSame([[], ['pay-with-cash']], [$failed->expected, $failed->output]);
    }

    #[Test]
    public function a_scorer_reads_a_different_key_of_the_expected_values_and_keeps_the_name_of_its_field(): void
    {
        $scorer = IncludesOneOf::field('hit_at_k')->expectedIn('articles');

        $score = $scorer->score(['hit_at_k' => ['cancel-a-trip']], ['articles' => ['cancel-a-trip']]);

        $this->assertSame(['hit_at_k', ['cancel-a-trip'], true], [$score?->name, $score?->expected, $score?->passed]);
        $this->assertNull($scorer->score(['hit_at_k' => ['cancel-a-trip']], ['hit_at_k' => ['cancel-a-trip']]));
    }

    #[Test]
    public function a_scorer_with_one_expected_value_for_each_case_does_not_read_the_expected_values_of_the_case(): void
    {
        $scorer = Equals::field('readable')->expecting([]);

        $passed = $scorer->score(['readable' => []], []);
        $failed = $scorer->score(['readable' => ['refund-policy#0']], ['readable' => ['refund-policy#0']]);

        $this->assertSame(['readable', [], [], true], [$passed?->name, $passed?->expected, $passed?->output, $passed?->passed]);
        $this->assertSame([[], ['refund-policy#0'], false], [$failed?->expected, $failed?->output, $failed?->passed]);
        $this->assertNull($scorer->score(['hit_at_k' => []], ['readable' => []]), 'An output without the key of the scorer has no score.');
    }

    /**
     * @param  list<string>  $accepted
     * @param  list<string>  $output
     */
    private function includesOneOf(array $accepted, array $output): ?Score
    {
        return IncludesOneOf::field('source')->score(['source' => $output], ['source' => $accepted]);
    }

    private function exactMatch(mixed $expected, mixed $output): bool
    {
        return (bool) ExactMatch::field('field')->score(['field' => $output], ['field' => $expected])?->passed;
    }

    private function equals(mixed $expected, mixed $output): bool
    {
        return (bool) Equals::field('field')->score(['field' => $output], ['field' => $expected])?->passed;
    }
}
