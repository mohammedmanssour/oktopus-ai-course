<?php

namespace Modules\Support\HelpArticles;

use Normalizer;

/**
 * The clean stage of the ingestion (ADR 0037): it removes what is not content from the text of a document, before
 * the text is divided into chunks. What stays in the text gets a vector and a place in a prompt, so each character
 * that carries no meaning is a cost, and it moves the vector away from the meaning.
 *
 * The help articles are Markdown that an admin wrote, so the rules are few:
 *
 * 1. One Unicode form for each character (NFC). "é" as one character and "e" with an accent mark as two characters
 *    look the same, and they have different bytes.
 * 2. One form of line end: a line feed.
 * 3. No HTML comment. A comment is a note for the editors of the article, not a rule for a reader.
 * 4. No character that cannot be seen: the zero-width space, the word joiner, the soft hyphen, the byte order
 *    mark, and each control character but the line feed and the tab. A copy from a web page or a document brings
 *    them. The zero-width joiner and non-joiner stay: Arabic and Persian words and some emoji need them.
 * 5. A no-break space becomes a space, no line ends with a space, and no more than one empty line is between two
 *    blocks.
 *
 * The Markdown marks stay: a heading, a list, and a table give the text its structure, and the model reads them. A
 * text that needs no change comes back the same, so the clean stage is safe to run again.
 */
final class CleanText
{
    public static function clean(string $text): string
    {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);
        $text = $normalized === false ? $text : $normalized;

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = self::replace('/<!--.*?-->/su', '', $text);
        $text = self::replace('/[\x{200B}\x{2060}\x{00AD}\x{FEFF}]|[^\P{Cc}\n\t]/u', '', $text);
        $text = self::replace('/[\x{00A0}\x{202F}]/u', ' ', $text);
        $text = self::replace('/[ \t]+$/mu', '', $text);
        $text = self::replace('/\n{3,}/u', "\n\n", $text);

        return trim($text);
    }

    /**
     * preg_replace(), with the text unchanged when the text is not valid UTF-8.
     */
    private static function replace(string $pattern, string $replacement, string $text): string
    {
        return preg_replace($pattern, $replacement, $text) ?? $text;
    }
}
