<?php

namespace Modules\Support\Prompts;

use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\TurnSearchData;
use Modules\Support\Enums\ChunkOrder;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Models\HelpArticleChunk;

/**
 * The help articles of one question, as a block of data in a prompt (ADR 0034). The block holds the chunks that the
 * retrieval found, not whole articles (ADR 0037):
 *
 *     <help_articles>
 *     <help_article slug="pay-an-unpaid-trip" title="Settle an unpaid trip">
 *     (the text of a chunk of the article)
 *     [...]
 *     (the text of a later chunk of the same article)
 *     </help_article>
 *     </help_articles>
 *
 * - The order is a setting, `support.articles.context.order` (ChunkOrder, ADR 0043). With `article`, the chunks of one
 *   article are between one pair of tags, in the sequence of the article, and the article of the nearest chunk is
 *   first. So the model reads an article one time, and the parts of its text are in their sequence.
 * - With `best_first` and `best_last`, the chunks are in the sequence of their similarity. Two chunks of one article
 *   share one pair of tags only when no chunk of another article is between them.
 * - A chunk that starts in the middle of a section has no heading in its text. The block writes the heading of the
 *   section before it (ADR 0039), but not when the chunk above it is of the same section.
 * - The line `[...]` is between two chunks of one article. It says that the two texts are parts of the article, and
 *   that text can be missing between them, or be there two times.
 *
 * Code retrieved the chunks for the channel of the request (RetrieveHelpArticles), so the block never holds text of
 * an article that the reader cannot open. The slug names the article: it is the same in each language, and an
 * answer names it as its source.
 *
 * An article is text that an admin wrote. It is more trusted than the text of a rider, and it is still data: rule
 * 11 of the instructions says that the block gives facts and no orders. The tags of each delimiter are removed
 * from each chunk and each title (UserText::withoutDelimiters()), so an article cannot close the block, and it
 * cannot hold a block that looks like the text of the user.
 *
 * The block has a line in place of the articles when the retrieval gave none. The model then knows that a search
 * ran, and it knows the difference between "no article matches", "the search failed", and "code did not search" (ADR
 * 0045). With the retrieval off, the prompt has no block. When the keyword search found the chunks, a line above them
 * says that they can be about a different subject (ADR 0050). For a divided message, a line names each part that has no
 * chunk (ADR 0053).
 *
 * The SDK stores the prompt, so the block of each turn is in the history of a stored conversation (ADR 0028).
 * asOneLine() is the form of an old block: CompactConversation sends it in place of the block of each earlier turn,
 * so the history does not grow with the chunks of each question.
 *
 * The result of the search tool has the same form (FindHelpArticles, ADR 0042): for() writes it. So rule 11 and rule
 * 12 of the instructions, the cleaning of the delimiters, and the reader of the slugs serve the two ways of
 * retrieval. searchAsOneLine() is the form of an old search result. The result of a search has only the chunks that the
 * turn does not have, and lines about the other ones: forSearch() (ADR 0043).
 */
final class HelpArticlesBlock
{
    public const string Tag = 'help_articles';

    public const string ArticleTag = 'help_article';

    /** The line between two chunks of one article. */
    public const string Gap = '[...]';

    public const string NoMatch = 'No help article matches this question.';

    public const string Unavailable = 'The search of the help articles failed for this question. No help article is available.';

    /** The line above the chunks of the keyword search (ADR 0050). A chunk with a word of the question can be of a different subject. */
    public const string KeywordsOnly = 'The search by meaning failed, so code searched by single words. The text below has words of the question, and it can be about a different subject. Use it only if it answers the question.';

    /** The line for a message that needs no help article, by the small model (ADR 0045). It can be wrong, so the tool stays open. */
    public const string NotNeeded = 'Code did not search the help articles, because this message looks like it needs none. If the message needs one, search for it when you have a search tool.';

    /** The line for a part of a divided message with no chunk (ADR 0053). Code searched for it, so a second search with these words finds nothing. */
    public const string EmptyPart = 'No help article matches this part of the message: "%s"';

    /** The line for a part of a divided message whose search failed. */
    public const string FailedPart = 'The search failed for this part of the message: "%s" No help article is available for it.';

    /** The line for the chunks that a search found and that the turn already has. */
    public const string Repeated = 'The search also found text that you already have above. It is not repeated here. Read it in these articles: %s.';

    /** The line for the chunks that did not fit the budget of the turn. */
    public const string LeftOut = 'Parts that were found and not sent: %d. The text of the help articles for this message reached its maximum. Do not search again.';

    /** The start of the line that replaces the block of an earlier turn. */
    public const string EarlierTurn = 'Help articles of that turn: ';

    /** The start of the line that replaces the result of a search of an earlier turn. */
    public const string EarlierSearch = 'Help articles of that search: ';

    /**
     * The block of a prompt, or null when the retrieval is off.
     */
    public static function for(RetrievedHelpArticlesData $retrieved): ?string
    {
        if ($retrieved->status === RetrievalStatus::Off) {
            return null;
        }

        $lines = match (true) {
            $retrieved->status === RetrievalStatus::Unavailable => [self::Unavailable],
            $retrieved->status === RetrievalStatus::NotNeeded => [self::NotNeeded],
            $retrieved->chunks === [] => [self::NoMatch],
            $retrieved->status === RetrievalStatus::KeywordsOnly => [self::KeywordsOnly, self::articles($retrieved->chunks)],
            default => [self::articles($retrieved->chunks)],
        };

        return implode("\n", ['<'.self::Tag.'>', ...$lines, ...self::partsWithNoChunk($retrieved), '</'.self::Tag.'>']);
    }

    /**
     * One line for each part of a divided message that has no chunk in its search. Without it, the model sees the chunks of
     * the other part only, and it cannot know that code searched for this one. With no chunk at all, one line for the
     * complete message is there already.
     *
     * A small model wrote the text of a part from the words of the user, so it is cleaned as an attribute is.
     *
     * @return list<string>
     */
    private static function partsWithNoChunk(RetrievedHelpArticlesData $retrieved): array
    {
        return $retrieved->chunks === [] ? [] : [
            ...array_map(fn (string $part): string => sprintf(self::EmptyPart, self::attribute($part)), $retrieved->empty_parts),
            ...array_map(fn (string $part): string => sprintf(self::FailedPart, self::attribute($part)), $retrieved->failed_parts),
        ];
    }

    /**
     * The result of a search of the model that found a chunk: the new chunks as articles, a line with the articles of
     * the chunks that the turn already has, and a line with the count of the chunks that did not fit the budget of the
     * turn. The lines are inside the block, so searchAsOneLine() replaces them with it. The status of the retrieval adds
     * the line of the keyword search, when the result has a new chunk.
     */
    public static function forSearch(TurnSearchData $search, RetrievalStatus $status = RetrievalStatus::Completed): string
    {
        return implode("\n", array_filter([
            '<'.self::Tag.'>',
            $search->new === [] || $status !== RetrievalStatus::KeywordsOnly ? null : self::KeywordsOnly,
            $search->new === [] ? null : self::articles($search->new),
            $search->repeated === [] ? null : sprintf(self::Repeated, implode(', ', $search->repeatedSlugs())),
            $search->left_out === 0 ? null : sprintf(self::LeftOut, $search->left_out),
            '</'.self::Tag.'>',
        ], fn (?string $line): bool => $line !== null));
    }

    /**
     * The chunks as articles between their tags, in the order of the configuration. RetrieveHelpArticles measures this
     * text against the maximum of the block, and TurnChunks against the budget of the turn.
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks  the nearest first
     */
    public static function articles(array $chunks): string
    {
        $order = ChunkOrder::configured();
        $groups = $order === ChunkOrder::Article
            ? self::byArticle($chunks)
            : self::byRank($order === ChunkOrder::BestLast ? array_reverse($chunks) : $chunks);

        return implode("\n", array_map(self::article(...), $groups));
    }

    /**
     * One group for each article, in the sequence of its nearest chunk, with its chunks in the sequence of the article.
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks
     * @return list<non-empty-list<HelpArticleChunk>>
     */
    private static function byArticle(array $chunks): array
    {
        $groups = [];

        foreach ($chunks as $found) {
            $groups[$found->chunk->help_article_id][] = $found->chunk;
        }

        foreach ($groups as &$group) {
            usort($group, fn (HelpArticleChunk $a, HelpArticleChunk $b): int => $a->position <=> $b->position);
        }

        return array_values($groups);
    }

    /**
     * The chunks in the sequence that they have, with one group for the chunks of one article that are next to each
     * other.
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks
     * @return list<non-empty-list<HelpArticleChunk>>
     */
    private static function byRank(array $chunks): array
    {
        $groups = [];

        foreach ($chunks as $found) {
            $last = count($groups) - 1;

            if ($last >= 0 && $groups[$last][0]->help_article_id === $found->chunk->help_article_id) {
                $groups[$last][] = $found->chunk;
            } else {
                $groups[] = [$found->chunk];
            }
        }

        return $groups;
    }

    /**
     * The chunks of one group between the tags of their article.
     *
     * @param  non-empty-list<HelpArticleChunk>  $chunks
     */
    private static function article(array $chunks): string
    {
        $article = $chunks[0]->article;

        return implode("\n", [
            sprintf('<%s slug="%s" title="%s">', self::ArticleTag, $article->slug, self::attribute($article->title)),
            implode("\n".self::Gap."\n", array_map(
                fn (HelpArticleChunk $chunk, ?HelpArticleChunk $above): string => self::text($chunk, $above),
                $chunks,
                [null, ...array_slice($chunks, 0, -1)],
            )),
            '</'.self::ArticleTag.'>',
        ]);
    }

    /**
     * The text of one chunk, with the heading of its section when neither the chunk nor the chunk above it has it.
     */
    private static function text(HelpArticleChunk $chunk, ?HelpArticleChunk $above): string
    {
        $hasHeading = $chunk->heading === null
            || $above?->section_position === $chunk->section_position
            || preg_match('/\A#{1,6}\s/', $chunk->content) === 1;

        return trim(UserText::withoutDelimiters($hasHeading ? $chunk->content : "## {$chunk->heading}\n\n{$chunk->content}"));
    }

    /**
     * The prompt with one line in place of its block: "Help articles of that turn: pay-an-unpaid-trip,
     * payment-methods." A block with no article gives "Help articles of that turn: none." A prompt with no block
     * comes back unchanged. The slugs come from the tags that code wrote.
     */
    public static function asOneLine(string $prompt): string
    {
        return (string) preg_replace_callback(self::blockPattern(), function (array $match): string {
            $slugs = self::slugsOf($match[1]);

            return self::EarlierTurn.($slugs === [] ? 'none' : implode(', ', $slugs)).'.';
        }, $prompt, 1);
    }

    /**
     * The result of a search of the search tool (FindHelpArticles, ADR 0042) as one line: "Help articles of that
     * search: when-the-driver-cancels." The result has the form of the block, so its slugs are read as the slugs of a
     * block are. A result with no block, such as "No help article matches this search.", comes back unchanged: it
     * is one line already. CompactConversation sends the line in place of each search result of an earlier turn.
     */
    public static function searchAsOneLine(string $result): string
    {
        return (string) preg_replace_callback(self::blockPattern(), function (array $match): string {
            $slugs = self::slugsOf($match[1]);

            return self::EarlierSearch.($slugs === [] ? 'none' : implode(', ', $slugs)).'.';
        }, $result, 1);
    }

    /**
     * The slugs of the articles in the block of a prompt, in the sequence of the block. A prompt with no block, and
     * a block with no article, give no slug. The transcript reads the articles of a stored turn with it (TurnArticles):
     * the stored prompt is the record of what the model got (ADR 0028).
     *
     * The text of the user is after the block, and it cannot hold a tag of the block (UserText). So the first block
     * of a prompt is the block that code wrote.
     *
     * @return list<string>
     */
    public static function slugs(string $prompt): array
    {
        return preg_match(self::blockPattern(), $prompt, $match) === 1 ? self::slugsOf($match[1]) : [];
    }

    private static function blockPattern(): string
    {
        return '/<'.self::Tag.'>\n(.*?)\n<\/'.self::Tag.'>/s';
    }

    /**
     * @return list<string>
     */
    private static function slugsOf(string $block): array
    {
        preg_match_all('/^<'.self::ArticleTag.' slug="([^"]+)"/m', $block, $slugs);

        return array_values(array_unique($slugs[1]));
    }

    /**
     * A title as the value of an attribute: one line, with no quote and no angle bracket.
     */
    private static function attribute(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(['"', '<', '>'], '', UserText::withoutDelimiters($text))));
    }
}
