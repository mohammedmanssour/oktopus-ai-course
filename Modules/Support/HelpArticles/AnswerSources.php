<?php

namespace Modules\Support\HelpArticles;

use Illuminate\Support\Str;
use Modules\Support\Data\SourceData;
use Modules\Support\Models\HelpArticle;
use Modules\Users\Enums\Channel;

/**
 * The sources of an answer (ADR 0035). The model names each help article that it used with a line at the end of
 * the answer, `[SOURCE: pay-an-unpaid-trip]` (rule 12 of the instructions). The answer is plain text in a stream,
 * so a marker in the text is the only form that the model can write.
 *
 * read() removes each marker from the text and looks for each slug among the help articles that the channel of the
 * reader can open (HelpArticle::readableIn()). A slug that is there is a source, with its title from the table. A
 * slug that is not there is unknown: an invented slug, a slug of an admin policy in the user app, or an article that
 * was removed. An unknown slug is never shown, and LogAnswer writes a warning for it. So each source that the app
 * shows exists, and the reader can open it.
 *
 * The check does not prove that the article was in the block of this turn, and it does not prove that the answer
 * agrees with the article. Module 13 adds the first check, and Module 24 a judge for the second.
 *
 * A marker can be anywhere in the text, and in upper or lower case. A marker that the output limit cut at the end of
 * the text, such as `[SOURCE: pay-an-un`, is removed and names no source.
 */
final readonly class AnswerSources
{
    /** One marker, with the text between the colon and the closing bracket. */
    private const string Marker = '/[ \t]*\[SOURCE:([^\]\n]*)\]/iu';

    /** The start of a marker at the end of the text, with no closing bracket: the output limit cut it. */
    private const string CutMarker = '/[ \t]*\[(?:S(?:O(?:U(?:R(?:C(?:E(?::[^\]\n]*)?)?)?)?)?)?)?$/iu';

    /** The form of a slug: the name of a help article file. */
    private const string Slug = '/^[a-z0-9-]{1,100}$/';

    /**
     * @param  string  $text  the text without the markers
     * @param  list<SourceData>  $sources  the articles that the reader can open, in the sequence of the markers
     * @param  list<string>  $unknown  the slugs that no article for the reader has
     */
    private function __construct(
        public string $text,
        public array $sources,
        public array $unknown,
    ) {}

    /**
     * The sources of one text, for the reader of the channel. One query, and no query for a text with no marker.
     */
    public static function read(string $text, Channel $channel): self
    {
        return self::readAll([$text], $channel)[0];
    }

    /**
     * The sources of each text, for the reader of the channel, with one query for all of them: the transcript reads a
     * page of answers.
     *
     * @param  list<string>  $texts
     * @return list<self>
     */
    public static function readAll(array $texts, Channel $channel): array
    {
        $named = array_map(self::slugs(...), $texts);
        $slugs = array_values(array_unique(array_merge([], ...$named)));

        $titles = $slugs === [] ? [] : HelpArticle::query()
            ->readableIn($channel)
            ->whereIn('slug', $slugs)
            ->pluck('title', 'slug')
            ->all();

        return array_map(fn (string $text, array $slugs): self => new self(
            self::withoutMarkers($text),
            array_values(array_map(
                fn (string $slug): SourceData => SourceData::fromArray(['slug' => $slug, 'title' => $titles[$slug]]),
                array_filter($slugs, fn (string $slug): bool => isset($titles[$slug])),
            )),
            array_values(array_filter($slugs, fn (string $slug): bool => ! isset($titles[$slug]))),
        ), $texts, $named);
    }

    /**
     * The slugs that the markers of the text name, in lower case, each one time, in the sequence of the text. A
     * value that is not in the form of a slug is kept, cut to 100 characters, so the warning shows it.
     *
     * @return list<string>
     */
    public static function slugs(string $text): array
    {
        preg_match_all(self::Marker, $text, $matches);

        $slugs = array_map(function (string $value): string {
            $slug = Str::lower(trim($value));

            return preg_match(self::Slug, $slug) === 1 ? $slug : Str::limit($slug, 100);
        }, $matches[1]);

        return array_values(array_unique($slugs));
    }

    /**
     * The text with no marker and no cut marker, and with no empty line that a marker leaves at the end.
     */
    public static function withoutMarkers(string $text): string
    {
        $text = (string) preg_replace([self::Marker, self::CutMarker], '', $text);

        return rtrim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }
}
