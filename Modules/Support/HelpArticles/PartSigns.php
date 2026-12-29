<?php

namespace Modules\Support\HelpArticles;

/**
 * Says if a message can have two parts, with no model (ADR 0056). DivideQuestion calls the small model only for a message
 * with a sign, so a message with one subject does not wait for it.
 *
 * A sign is not a decision. The small model still decides if the message has two subjects. So the two errors do not cost the
 * same: a sign for no reason costs one short wait, and a missing sign leaves the message to the search tool of the assistant
 * (ADR 0053).
 *
 * The signs, in English and in Arabic:
 *
 * - two question marks or more, each after some text. "Why??" has one.
 * - a second question that starts after "and", "or", or a comma, such as "and how do I", or after the Arabic "و", such as
 *   "وهل". The word "and" alone is no sign: "he went through a red light and shouted at me" has one subject.
 *
 * A quoted text is not a question of the user, so the class does not read it: the app can show a message with a question.
 */
final class PartSigns
{
    /** The words that start a question. */
    private const string Starters = 'how|what|when|where|why|who|which|can|could|do|does|did|is|are|will|would|should|must';

    /** The Arabic words that start a question. "ما" is not here: "وما وصلني" is "and I did not get". */
    private const string ArabicStarters = 'هل|كيف|متى|ليش|لماذا|وين|أين|كم|شو|ماذا';

    public static function in(string $message): bool
    {
        $text = (string) preg_replace('/"[^"]*"|“[^”]*”|«[^»]*»/u', ' ', $message);

        return (int) preg_match_all('/[\p{L}\p{N}][^?؟]*[?؟]/u', $text) > 1
            || preg_match('/[\p{L}\p{N}].*?(?:\b(?:and|or)\s+(?:also\s+)?|,\s*)(?:'.self::Starters.')\b(?!\s+not\b)/isu', $text) === 1
            || preg_match('/[\p{L}\p{N}].*?[\s،,]و\s?(?:'.self::ArabicStarters.')(?!\p{L})/su', $text) === 1;
    }
}
