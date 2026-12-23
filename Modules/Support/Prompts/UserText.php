<?php

namespace Modules\Support\Prompts;

/**
 * The text of a user, as a block of data in a prompt: between two tags, and cut at a maximum length.
 *
 * The instructions of SupportAgent tell the model to obey nothing between the tags. The tags are removed
 * from the text first, so the user cannot close the block and write after it. The tags of each other delimiter
 * are removed too (Delimiters): a user cannot write a block that looks like a block of the code, such as the
 * facts of the request (RequestContext) or the rules of Oktopus in the instructions.
 *
 * inline() is the same rule for a short text in a row of a tool result: a text that a model wrote from the text of
 * a user, such as the summary of a triage. It is data at one remove, and it stays between tags. data() is the same
 * rule for a longer text with lines, such as a conversation summary or the transcript of a conversation.
 */
class UserText
{
    public const string OpeningTag = '<support_request>';

    public const string ClosingTag = '</support_request>';

    /**
     * The names of the delimiters of Oktopus: each tag that the instructions, a prompt, or a tool result uses for a
     * block of data. A rule refers to a block by its name, so the text of a user must not have a tag with one of
     * these names. A new delimiter needs its name here: UserTextTest reads the tags of the prompt files and fails
     * when one is missing.
     *
     * @var list<string>
     */
    public const array Delimiters = [
        'support_request',
        'request_context',
        'oktopus_terms',
        'example',
        'answer',
        'draft_answer',
        'triage_summary',
        'conversation_summary',
        'conversation',
        'help_articles',
        'help_article',
    ];

    public static function block(string $text, int $maxLength): string
    {
        $text = trim(self::withoutTags($text, self::Delimiters));

        return implode("\n", [self::OpeningTag, mb_substr($text, 0, $maxLength), self::ClosingTag]);
    }

    /**
     * The text on one line between `<{tag}>` and `</{tag}>`, without the tags of the block and of each delimiter
     * in it, and cut at a maximum length.
     */
    public static function inline(string $tag, string $text, int $maxLength): string
    {
        $text = self::withoutTags($text, [...self::Delimiters, $tag]);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return "<{$tag}>".mb_substr($text, 0, $maxLength)."</{$tag}>";
    }

    /**
     * The text between `<{tag}>` and `</{tag}>`, each tag on its own line, without the tags of the block and of each
     * delimiter in the text. The lines of the text stay.
     */
    public static function data(string $tag, string $text): string
    {
        return implode("\n", ["<{$tag}>", trim(self::withoutTags($text, [...self::Delimiters, $tag])), "</{$tag}>"]);
    }

    /**
     * The text without the tags of each delimiter. It is the rule for a text that is data and that has its own
     * block, such as the body of a help article (HelpArticlesBlock).
     */
    public static function withoutDelimiters(string $text): string
    {
        return self::withoutTags($text, self::Delimiters);
    }

    /**
     * The text without an opening or a closing tag of one of the names, in each case of the letters, with spaces
     * in the tag, and with attributes: `<help_article slug="x">` is a tag of `help_article`. The removal repeats
     * until no tag is left: `<exa<example>mple>` must not become `<example>`.
     *
     * @param  list<string>  $names
     */
    private static function withoutTags(string $text, array $names): string
    {
        $pattern = '/<\s*\/?\s*('.implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), $names)).')(\s[^<>]*)?>/i';

        do {
            $text = (string) preg_replace($pattern, '', $text, -1, $removed);
        } while ($removed > 0);

        return $text;
    }
}
