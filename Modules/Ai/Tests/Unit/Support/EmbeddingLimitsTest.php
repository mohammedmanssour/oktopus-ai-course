<?php

namespace Modules\Ai\Tests\Unit\Support;

use Modules\Ai\Support\EmbeddingLimits;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmbeddingLimitsTest extends TestCase
{
    #[Test]
    public function the_limits_are_the_limits_of_the_embedding_model_of_the_configuration(): void
    {
        $limits = EmbeddingLimits::fromConfig();

        $this->assertSame(32_000, $limits->maxTextTokens);
        $this->assertSame(1_000, $limits->maxRequestTexts);
        $this->assertSame(320_000, $limits->maxRequestTokens);
    }

    #[Test]
    public function the_most_tokens_of_a_text_are_its_bytes_and_the_instruction_of_the_input_type(): void
    {
        // 16 bytes.
        $this->assertSame(116, EmbeddingLimits::maxTokensOf('How do I pay it?'));
        // 20 characters, 37 bytes: each Arabic letter has 2 bytes.
        $this->assertSame(137, EmbeddingLimits::maxTokensOf('كيف أدفع ثمن الرحلة؟'));
    }

    #[Test]
    public function the_bytes_are_counted_after_the_normalization_of_the_tokenizer(): void
    {
        // "e" and a combining accent are 3 bytes. NFC makes one character "é" of 2 bytes.
        $this->assertSame(102, EmbeddingLimits::maxTokensOf("e\u{0301}"));
    }

    #[Test]
    public function a_text_fits_up_to_the_limit_and_not_above_it(): void
    {
        $limits = new EmbeddingLimits(maxTextTokens: 1_000, maxRequestTexts: 10, maxRequestTokens: 5_000);

        $this->assertTrue($limits->fits(str_repeat('a', 900)));
        $this->assertFalse($limits->fits(str_repeat('a', 901)));
    }

    #[Test]
    public function the_texts_are_divided_into_requests_by_the_count_and_by_the_tokens(): void
    {
        $texts = ['a', 'b', 'c'];

        $this->assertSame([], EmbeddingLimits::fromConfig()->requests([]));
        $this->assertSame([$texts], EmbeddingLimits::fromConfig()->requests($texts));
        $this->assertSame([['a', 'b'], ['c']], (new EmbeddingLimits(maxTextTokens: 1_000, maxRequestTexts: 2, maxRequestTokens: 5_000))->requests($texts));
        $this->assertSame([['a', 'b'], ['c']], (new EmbeddingLimits(maxTextTokens: 1_000, maxRequestTexts: 10, maxRequestTokens: 202))->requests($texts));
    }
}
