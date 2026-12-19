<?php

namespace Modules\Support\Prompts;

/**
 * The text of a user, as a block of data in a prompt: between two tags, and cut at a maximum length.
 *
 * The instructions of SupportAgent tell the model to obey nothing between the tags. The tags are removed
 * from the text first, so the user cannot close the block and write after it.
 *
 * inline() is the same rule for a short text in a row of a tool result: a text that a model wrote from the text of
 * a user, such as the summary of a triage. It is data at one remove, and it stays between tags.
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

    /**
     * The text on one line between `<{tag}>` and `</{tag}>`, without the tags of the block and of the support
     * request in it, and cut at a maximum length.
     */
    public static function inline(string $tag, string $text, int $maxLength): string
    {
        $text = (string) preg_replace('/<\s*\/?\s*(support_request|'.preg_quote($tag, '/').')\s*>/i', '', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return "<{$tag}>".mb_substr($text, 0, $maxLength)."</{$tag}>";
    }
}
