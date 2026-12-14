<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\ExactMatch;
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

    private function exactMatch(mixed $expected, mixed $output): bool
    {
        return (bool) ExactMatch::field('field')->score(['field' => $output], ['field' => $expected])?->passed;
    }

    private function equals(mixed $expected, mixed $output): bool
    {
        return (bool) Equals::field('field')->score(['field' => $output], ['field' => $expected])?->passed;
    }
}
