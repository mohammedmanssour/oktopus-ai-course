<?php

namespace Modules\Support\Prompts;

/**
 * The text of a user, as a block of data in a prompt: between two tags, and cut at a maximum length.
 *
 * The instructions of SupportAgent tell the model to obey nothing between the tags. The tags are removed
 * from the text first, so the user cannot close the block and write after it.
 */
class UserText
{
    public const string OpeningTag = '<support_request>';

    public const string ClosingTag = '</support_request>';

    public static function block(string $text, int $maxLength): string
    {
        $text = trim((string) preg_replace('/<\s*\/?\s*support_request\s*>/i', '', $text));

        return implode("\n", [self::OpeningTag, mb_substr($text, 0, $maxLength), self::ClosingTag]);
    }
}
