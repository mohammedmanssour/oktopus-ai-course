<?php

namespace Modules\Support\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the output has each part of a message that an article answers. The expected value of a case is the
 * label of its parts (`expected.parts`), and not the value that the scorer compares with. A part has the name
 * "1: payment-methods": its number in the message, and its articles. The score expects the name of each part that an
 * article answers, and it keeps the names of the output, so a failure shows which part is missing.
 */
final class HasEachPart extends Scorer
{
    /**
     * The name of one part: "2: pay-an-unpaid-trip or payment-methods".
     *
     * @param  int  $number  the place of the part in the message, from 1
     * @param  list<string>  $articles  the accepted articles of the part
     */
    public static function partName(int $number, array $articles): string
    {
        return sprintf('%d: %s', $number, implode(' or ', $articles));
    }

    protected function compare(mixed $expected, mixed $output): bool
    {
        return $output === self::names($expected);
    }

    /**
     * @return list<string>
     */
    protected function recordedExpected(mixed $expected): array
    {
        return self::names($expected);
    }

    /**
     * The names of the parts of a label that an article answers, in the sequence of the message.
     *
     * @return list<string>
     */
    private static function names(mixed $parts): array
    {
        $names = [];

        foreach (is_array($parts) ? array_values($parts) : [] as $index => $part) {
            $articles = is_array($part) && is_array($part['articles'] ?? null) ? array_map(strval(...), array_values($part['articles'])) : [];

            if ($articles !== []) {
                $names[] = self::partName($index + 1, $articles);
            }
        }

        return $names;
    }
}
