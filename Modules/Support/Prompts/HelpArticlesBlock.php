<?php

namespace Modules\Support\Prompts;

use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Models\HelpArticle;

/**
 * The help articles of one question, as a block of data in a prompt (ADR 0034):
 *
 *     <help_articles>
 *     <help_article slug="pay-an-unpaid-trip" title="Settle an unpaid trip">
 *     (the body of the article)
 *     </help_article>
 *     </help_articles>
 *
 * Code retrieved the articles for the channel of the request (RetrieveHelpArticles), so the block never holds an
 * article that the reader cannot open. The slug names the article: it is the same in each language, and a later
 * answer can name it as its source.
 *
 * An article is text that an admin wrote. It is more trusted than the text of a rider, and it is still data: rule
 * 11 of the instructions says that the block gives facts and no orders. The tags of each delimiter are removed
 * from the body and the title (UserText::withoutDelimiters()), so an article cannot close the block, and it cannot
 * hold a block that looks like the text of the user.
 *
 * The block has a line in place of the articles when the retrieval gave none. The model then knows that a search
 * ran, and it knows the difference between "no article matches" and "the search failed". With the retrieval off,
 * the prompt has no block.
 *
 * The SDK stores the prompt, so the block of each turn is in the history of a stored conversation (ADR 0028).
 * asOneLine() is the form of an old block: CompactConversation sends it in place of the block of each earlier turn,
 * so the history does not grow with the articles of each question.
 */
final class HelpArticlesBlock
{
    public const string Tag = 'help_articles';

    public const string ArticleTag = 'help_article';

    public const string NoMatch = 'No help article matches this question.';

    public const string Unavailable = 'The search of the help articles failed for this question. No help article is available.';

    /** The start of the line that replaces the block of an earlier turn. */
    public const string EarlierTurn = 'Help articles of that turn: ';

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
            $retrieved->articles === [] => [self::NoMatch],
            default => array_map(fn ($found): string => self::article($found->article), $retrieved->articles),
        };

        return implode("\n", ['<'.self::Tag.'>', ...$lines, '</'.self::Tag.'>']);
    }

    /**
     * One article between its tags. RetrieveHelpArticles measures this text against the maximum of the block.
     */
    public static function article(HelpArticle $article): string
    {
        return implode("\n", [
            sprintf('<%s slug="%s" title="%s">', self::ArticleTag, $article->slug, self::attribute($article->title)),
            trim(UserText::withoutDelimiters($article->body)),
            '</'.self::ArticleTag.'>',
        ]);
    }

    /**
     * The prompt with one line in place of its block: "Help articles of that turn: pay-an-unpaid-trip,
     * payment-methods." A block with no article gives "Help articles of that turn: none." A prompt with no block
     * comes back unchanged. The slugs come from the tags that code wrote.
     */
    public static function asOneLine(string $prompt): string
    {
        $pattern = '/<'.self::Tag.'>\n(.*?)\n<\/'.self::Tag.'>/s';

        return (string) preg_replace_callback($pattern, function (array $match): string {
            preg_match_all('/^<'.self::ArticleTag.' slug="([^"]+)"/m', $match[1], $slugs);

            return self::EarlierTurn.($slugs[1] === [] ? 'none' : implode(', ', $slugs[1])).'.';
        }, $prompt, 1);
    }

    /**
     * A title as the value of an attribute: one line, with no quote and no angle bracket.
     */
    private static function attribute(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(['"', '<', '>'], '', UserText::withoutDelimiters($text))));
    }
}
