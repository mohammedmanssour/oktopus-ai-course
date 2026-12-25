<?php

namespace Modules\Support\Tests\Unit\Streaming;

use Modules\Support\HelpArticles\AnswerSources;
use Modules\Support\Streaming\MarkerFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarkerFilterTest extends TestCase
{
    /**
     * The property of the filter: for each way to divide a text, the sent text is the text that the transcript shows.
     * The test divides each text at each position, at each pair of positions, and after each byte. A model divides a
     * text at positions that no one can select.
     */
    #[Test]
    #[DataProvider('texts')]
    public function for_each_way_to_divide_a_text_the_sent_text_is_the_text_of_the_transcript(string $text, string $expected): void
    {
        $this->assertSame($expected, AnswerSources::withoutMarkers($text));
        $this->assertSame($expected, $this->send(str_split($text)));

        $length = strlen($text);
        $different = [];

        for ($first = 0; $first <= $length; $first++) {
            for ($second = $first; $second <= $length; $second++) {
                $deltas = [substr($text, 0, $first), substr($text, $first, $second - $first), substr($text, $second)];

                if ($this->send($deltas) !== $expected) {
                    $different[] = $deltas;
                }
            }
        }

        $this->assertSame([], $different);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function texts(): array
    {
        return [
            'one source' => ["Tap Pay.\n\n[SOURCE: pay-an-unpaid-trip]", 'Tap Pay.'],
            'two sources' => ["Tap Pay.\n[SOURCE: payment-methods]\n[SOURCE: a-refused-payment]\n", 'Tap Pay.'],
            'a refusal' => ["I do not have this information.\n\n[NO_ANSWER]", 'I do not have this information.'],
            'lower case' => ["Tap Pay.\n[source: payment-methods]", 'Tap Pay.'],
            'a marker in the middle' => ["Tap Pay.\n\n[SOURCE: payment-methods]\n\nThen wait.", "Tap Pay.\n\nThen wait."],
            'a marker in a sentence' => ['Tap Pay [SOURCE: payment-methods], then wait.', 'Tap Pay, then wait.'],
            'only a marker' => ['[SOURCE: payment-methods]', ''],
            'a source that the output limit cut' => ["Tap Pay.\n[SOURCE: payment-me", 'Tap Pay.'],
            'a refusal that the output limit cut' => ["I do not know.\n[NO_ANS", 'I do not know.'],
            'a bracket that is not a marker' => ['Open [Settings] or [Notes], and tap [Pay].', 'Open [Settings] or [Notes], and tap [Pay].'],
            'a bracket with no end' => ['The list [1, 2, 3 has no end.', 'The list [1, 2, 3 has no end.'],
            'a line end in a marker' => ["[SOURCE: payment\nmethods] is text.", "[SOURCE: payment\nmethods] is text."],
            'two brackets' => ['Tap [[SOURCE: payment-methods]] now.', 'Tap [] now.'],
            'a marker in a marker' => ['Tap [NO_[SOURCE: a]ANSWER] now.', 'Tap [NO_ANSWER] now.'],
            'many empty lines' => ["One.\n\n\n\nTwo.\n \n", "One.\n\nTwo."],
            'Arabic text' => ["افتح الرحلة واضغط على دفع.\n[SOURCE: payment-methods]", 'افتح الرحلة واضغط على دفع.'],
            'no marker' => ['The final fare uses the real time of the trip.', 'The final fare uses the real time of the trip.'],
        ];
    }

    #[Test]
    public function text_that_cannot_be_a_marker_goes_out_at_once(): void
    {
        $filter = new MarkerFilter;

        $this->assertSame('Tap Pay', $filter->push('Tap Pay'));
        $this->assertSame('', $filter->push(' [S'));
        $this->assertSame(' [See', $filter->push('ee'));
    }

    /**
     * A marker has a maximum length. A `[SOURCE:` with a longer text is not a marker, so it cannot hold the answer.
     */
    #[Test]
    public function a_source_line_above_the_maximum_length_goes_out_as_text(): void
    {
        $atTheMaximum = '[SOURCE:'.str_repeat('a', AnswerSources::MaxSourceLength);
        $filter = new MarkerFilter;

        $this->assertSame('', $filter->push($atTheMaximum));
        $this->assertSame($atTheMaximum.'a', $filter->push('a'));
        $this->assertSame('', AnswerSources::withoutMarkers($atTheMaximum.']'));
        $this->assertSame($atTheMaximum.'a]', AnswerSources::withoutMarkers($atTheMaximum.'a]'));
    }

    /**
     * @param  list<string>  $deltas
     */
    private function send(array $deltas): string
    {
        $filter = new MarkerFilter;

        return implode('', array_map($filter->push(...), $deltas));
    }
}
