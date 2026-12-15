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
}
