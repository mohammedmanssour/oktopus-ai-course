<?php

namespace Modules\Support\HelpArticles;

use Illuminate\Support\Str;
use Modules\Support\Data\SourceData;
use Modules\Support\Models\HelpArticle;
use Modules\Users\Enums\Channel;

/**
 * The sources of an answer, and its refusal (ADR 0035 and ADR 0041). The model writes two markers in the text of an
 * answer. The answer is plain text in a stream, so a marker in the text is the only form that the model can write.
 *
 * - `[SOURCE: pay-an-unpaid-trip]`, on a line at the end, names a help article that gives a rule of the answer (rule
 *   12 of the instructions).
 * - `[NO_ANSWER]`, on the last line, says that the answer is a refusal: no help article of the turn answers the
 *   question (rule 2 of the instructions).
 *
 * read() removes each marker from the text. Then it makes three checks on each slug that a source line names:
 *
 * 1. The channel of the reader can open the article (HelpArticle::readableIn()). A slug that fails is unknown: an
 *    invented slug, a slug of an admin policy in the user app, or an article that was removed.
 * 2. The turn retrieved a chunk of the article (TurnArticles). A slug that fails is unretrieved: the article exists,
 *    and the model did not get its text in this turn. The model named it from an earlier turn, or from its memory.
 * 3. The answer is not a refusal. A refusal has no source, also when the model named one: an article that does not
 *    answer the question is not the source of "I do not have this information".
 *
 * Only a slug that passes each check is a source, with its title from the table and the section of its nearest chunk
 * in the turn. An unknown slug and an unretrieved slug are never shown, and LogAnswer writes a warning for each. So
 * each source that the app shows exists, the reader can open it, and the model got its text for this answer.
 *
 * The checks do not prove that the answer agrees with the article. Module 24 adds a judge for that.
 *
 * A marker can be anywhere in the text, and in upper or lower case. A marker that the output limit cut at the end of
 * the text, such as `[SOURCE: pay-an-un` or `[NO_ANS`, is removed. A cut source names no source, and a cut refusal
 * marker is no refusal: code cannot know what the model started to write.
 *
 * The stream removes the same markers while the model writes them (MarkerFilter, ADR 0048). It uses the patterns of this
 * class, so the stream and the transcript show the same text. For this, a marker has a maximum length, and
 * withoutMarkers() reads the text one time: text that comes together when a marker goes away is not a marker.
 */
final readonly class AnswerSources
{
    /**
     * The maximum length of the text between the colon and the closing bracket, in bytes. A slug has 100 characters at
     * most. A longer text is not a marker, so the stream does not wait for its end.
     */
    public const int MaxSourceLength = 200;

    /** The text of a source line between its colon and its closing bracket. */
    private const string SourceText = '[^\]\n]{0,'.self::MaxSourceLength.'}';

    /** One marker, with the text between the colon and the closing bracket. */
    private const string Marker = '/\[SOURCE:('.self::SourceText.')\]/i';

    /** The marker of a refusal. */
    private const string NoAnswerMarker = '/\[NO_ANSWER\]/i';

    /** Each complete marker, with the spaces before it. */
    private const string CompleteMarker = '[ \t]*\[(?:SOURCE:'.self::SourceText.'|NO_ANSWER)\]';

    /** The start of a marker at the end of the text, with no closing bracket: more text comes, or the output limit cut it. */
    private const string OpenMarker = '\[(?:S(?:O(?:U(?:R(?:C(?:E(?::'.self::SourceText.')?)?)?)?)?)?|N(?:O(?:_(?:A(?:N(?:S(?:W(?:E(?:R)?)?)?)?)?)?)?)?)?$';

    /** The form of a slug: the name of a help article file. */
    private const string Slug = '/^[a-z0-9-]{1,100}$/';

    /**
     * @param  string  $text  the text without the markers
     * @param  list<SourceData>  $sources  the articles that the app shows, in the sequence of the markers
     * @param  list<string>  $unknown  the slugs that no article for the reader has
     * @param  list<string>  $unretrieved  the slugs of articles that the reader can open and that the turn did not retrieve
     * @param  list<string>  $named  each slug that a source line names, also the ones that are not shown
     * @param  bool  $noAnswer  true when the text has the marker of a refusal
     */
    private function __construct(
        public string $text,
        public array $sources,
        public array $unknown,
        public array $unretrieved,
        public array $named,
        public bool $noAnswer,
    ) {}

    /**
     * The sources of one text, for the reader of the channel and the articles of its turn. One query, and no query
     * for a text with no source line.
     */
    public static function read(string $text, Channel $channel, TurnArticles $turn): self
    {
        return self::readAll([$text], $channel, [$turn])[0];
    }

    /**
     * The sources of each text, for the reader of the channel, with one query for all of them: the transcript reads a
     * page of answers. Each text has the articles of its own turn.
     *
     * @param  list<string>  $texts
     * @param  list<TurnArticles>  $turns  the articles of the turn of each text, in the sequence of the texts
     * @return list<self>
     */
    public static function readAll(array $texts, Channel $channel, array $turns): array
    {
        $named = array_map(self::slugs(...), $texts);
        $slugs = array_values(array_unique(array_merge([], ...$named)));

        $titles = $slugs === [] ? [] : HelpArticle::query()
            ->readableIn($channel)
            ->whereIn('slug', $slugs)
            ->pluck('title', 'slug')
            ->all();

        return array_map(function (string $text, array $slugs, TurnArticles $turn) use ($titles): self {
            $noAnswer = self::isRefusal($text);
            $readable = array_values(array_filter($slugs, fn (string $slug): bool => isset($titles[$slug])));
            $retrieved = array_values(array_filter($readable, $turn->has(...)));

            return new self(
                self::withoutMarkers($text),
                $noAnswer ? [] : array_map(fn (string $slug): SourceData => SourceData::fromArray([
                    'slug' => $slug,
                    'title' => $titles[$slug],
                    'heading' => $turn->section($slug)['heading'] ?? null,
                    'anchor' => $turn->section($slug)['anchor'] ?? null,
                ]), $retrieved),
                array_values(array_diff($slugs, $readable)),
                array_values(array_diff($readable, $retrieved)),
                $slugs,
                $noAnswer,
            );
        }, $texts, $named, $turns);
    }

    /**
     * True when the text has the marker of a refusal, in upper or lower case.
     */
    public static function isRefusal(string $text): bool
    {
        return preg_match(self::NoAnswerMarker, $text) === 1;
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
     * The text with no source line, no marker of a refusal, and no cut marker, and with no empty line that a marker
     * leaves at the end.
     */
    public static function withoutMarkers(string $text): string
    {
        $text = (string) preg_replace('/'.self::CompleteMarker.'|[ \t]*'.self::OpenMarker.'/iD', '', $text);

        return rtrim(self::withoutExtraLines($text));
    }

    /**
     * The text with no complete marker. The start of a marker at the end stays: in a stream, more text can come.
     */
    public static function withoutCompleteMarkers(string $text): string
    {
        return (string) preg_replace('/'.self::CompleteMarker.'/i', '', $text);
    }

    /**
     * The text with one empty line in each place where a removed marker left more.
     */
    public static function withoutExtraLines(string $text): string
    {
        return (string) preg_replace("/\n{3,}/", "\n\n", $text);
    }

    /**
     * The position in bytes of the `[` at the end of the text that can still become a marker, or null.
     */
    public static function openMarkerAt(string $text): ?int
    {
        return preg_match('/'.self::OpenMarker.'/iD', $text, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : null;
    }
}
