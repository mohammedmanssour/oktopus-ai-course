<?php

namespace Modules\Ai\Evals\Scorers;

use Modules\Ai\Evals\Scorer;

/**
 * Correct when the text of the output has no markdown that an app of Oktopus would show as it is: a heading, a
 * list marker at the start of a line, bold text, or a table row. The expected value of a case is a flag: the
 * case scores the field or does not. The score expects an empty list, and it keeps the list of the forms that
 * the text has, so a failure shows which form the model wrote.
 */
final class PlainText extends Scorer
{
    /**
     * The markdown forms that the scorer finds, by name.
     *
     * @var array<string, string>
     */
    private const array MarkdownForms = [
        'heading' => '/^[ \t]{0,3}#{1,6}[ \t]/mu',
        'list marker' => '/^[ \t]*(?:[-*+•]|\d{1,2}[.)])[ \t]+\S/mu',
        'bold' => '/\*\*\S|__\S/u',
        'table row' => '/^[ \t]*\|.*\|[ \t]*$/mu',
    ];

    protected function compare(mixed $expected, mixed $output): bool
    {
        return is_string($output) && $this->forms($output) === [];
    }

    /**
     * @return list<string>
     */
    protected function recorded(mixed $expected, mixed $output): array
    {
        return $this->forms($output);
    }

    /**
     * @return list<string>
     */
    protected function recordedExpected(mixed $expected): array
    {
        return [];
    }

    /**
     * The names of the markdown forms that the text has. No form when the value is not a string.
     *
     * @return list<string>
     */
    private function forms(mixed $text): array
    {
        if (! is_string($text)) {
            return [];
        }

        return array_keys(array_filter(
            self::MarkdownForms,
            fn (string $pattern): bool => preg_match($pattern, $text) === 1,
        ));
    }
}
