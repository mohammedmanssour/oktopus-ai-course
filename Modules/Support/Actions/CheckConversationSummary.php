<?php

namespace Modules\Support\Actions;

/**
 * Finds the values in a conversation summary that are not in the text that it summarizes: the turns, and the summary
 * before it (ADR 0023). A value is a number of the text: an id, an amount, a part of a date or of a time, a distance.
 * A summary with such a value is invented in that value, and Oktopus does not store it.
 *
 * It checks the wishes, the open questions, and the text. The notes have a stricter check: CheckConversationNotes
 * finds the values of each note in the message of its turn that is its source (ADR 0024).
 *
 * The check compares numbers, not words. "18 October" and "2026-10-18" both have the number 18, "1,992.91" and
 * "1992.91" are one number, and "112.60" and "112.6" are one number. So a summary can write a date or an amount in a
 * different form, and pass. A summary that calculates a new value, such as a sum of two fares, fails: the
 * instructions forbid that, and the value has no source.
 *
 * The check cannot find a value that the summary lost. The eval measures that, at the late turns of a script.
 */
final class CheckConversationSummary
{
    /**
     * The values of the summary that the source does not have, each one time, in the sequence of the summary.
     *
     * @param  array{wishes?: list<string>, open_questions?: list<string>, text?: string}  $summary
     * @param  string  $source  the text that the summary summarizes: the transcript and the summary before it
     * @return list<string>
     */
    public static function inventedValues(array $summary, string $source): array
    {
        $known = array_flip(self::numbers($source));
        $text = implode("\n", [...($summary['wishes'] ?? []), ...($summary['open_questions'] ?? []), $summary['text'] ?? '']);

        return array_values(array_unique(array_filter(self::numbers($text), fn (string $number): bool => ! isset($known[$number]))));
    }

    /**
     * The numbers of a text, each in one form: without the commas of the thousands, without zeros at the start, and
     * without zeros at the end of the decimals.
     *
     * @return list<string>
     */
    public static function numbers(string $text): array
    {
        preg_match_all('/\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?/', $text, $matches);

        return array_map(function (string $number): string {
            $number = str_replace(',', '', $number);

            if (str_contains($number, '.')) {
                $number = rtrim(rtrim($number, '0'), '.');
            }

            $number = ltrim($number, '0');

            return $number === '' || $number[0] === '.' ? '0'.$number : $number;
        }, $matches[0]);
    }
}
