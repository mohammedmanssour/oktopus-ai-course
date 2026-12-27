<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Modules\Support\HelpArticles\ExactTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ExactTermsTest extends TestCase
{
    /**
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('texts')]
    public function it_finds_the_exact_terms_of_a_text(string $text, array $expected): void
    {
        $this->assertSame($expected, ExactTerms::in($text));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function texts(): array
    {
        return [
            'a code only' => ['insufficient_funds', ['insufficient_funds']],
            'a code at the end of a sentence' => ['My bank sent Insufficient_Funds.', ['insufficient_funds']],
            'two codes' => ['Is it card_declined or expired_card?', ['card_declined', 'expired_card']],
            'one code two times' => ['expired_card, EXPIRED_CARD', ['expired_card']],
            'a code in an Arabic text' => ['البنك أرسل لي الكود expired_card. شو يعني؟', ['expired_card']],
            'a message in quotation marks' => ['The app says "You already  have an open trip."', ['you already have an open trip.']],
            'curved quotation marks' => ['I see “Sign in again” now', ['sign in again']],
            'French quotation marks' => ['يظهر «Sign in again»', ['sign in again']],
            'a message and a code' => ['The code card_declined, and "Try again"', ['try again', 'card_declined']],
            'an open quotation mark' => ['The app says "You already have an open trip.', []],
            'an apostrophe' => ["It's the driver's car", []],
            'empty quotation marks' => ['It says "" and " "', []],
            'an amount' => ['I paid 72.69 AED, or 1_000, and it says "72.69"', []],
            'an email address' => ['My email is sara_k@example.com or sara@mail_box.com', []],
            'a code with spaces' => ['insufficient funds', []],
            'a question with no exact term' => ['How do I pay it?', []],
            'an empty text' => ['', []],
        ];
    }

    #[Test]
    public function a_term_above_the_maximum_length_is_left_out_whole(): void
    {
        $longest = str_repeat('a', ExactTerms::MaxCharacters);

        $this->assertSame([$longest], ExactTerms::in("\"{$longest}\""));
        $this->assertSame(['expired_card'], ExactTerms::in("\"{$longest}a\" expired_card"));
    }

    #[Test]
    public function a_very_long_text_gives_at_most_the_maximum_count(): void
    {
        $text = implode(' ', array_map(fn (int $number): string => "code_{$number}", range(1, 5_000)));

        $this->assertSame(['code_1', 'code_2', 'code_3'], ExactTerms::in($text));
        $this->assertCount(ExactTerms::MaxTerms, ExactTerms::in($text));
    }

    #[Test]
    public function a_text_that_is_not_valid_utf_8_gives_its_terms_and_no_error(): void
    {
        $this->assertSame(['expired_card'], ExactTerms::in("\xB1 expired_card"));
    }
}
