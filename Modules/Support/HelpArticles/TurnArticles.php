<?php

namespace Modules\Support\HelpArticles;

use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Prompts\HelpArticlesBlock;

/**
 * The help articles of one turn: each article that has a chunk in the block of the prompt, by its slug (ADR 0041).
 * AnswerSources shows a source only when its article is here. So a source that the app shows is an article that the
 * model got in this turn, and not only an article that exists.
 *
 * Each article has the section of its nearest chunk in the turn: the heading, and the anchor of the heading in a
 * link. The app opens the source at that section. An article has no section when its nearest chunk is the text
 * before the first heading, or when the heading has no anchor.
 *
 * A turn gets its chunks from two ways of retrieval: the block of the prompt, and each result of the search tool
 * (FindHelpArticles, ADR 0042). A turn has its articles from one of two places:
 *
 * - ofChunks(): the chunks of the run, for an answer that the model wrote now (TurnChunks::articles()). It has the
 *   sections. ofRetrieved() is the same for a run with a block and no search.
 * - ofStored(): the stored prompt of an earlier turn and the stored results of its searches, for the transcript. A
 *   stored block has the slugs and not the rank of its chunks, so an article of a stored turn has no section.
 */
final readonly class TurnArticles
{
    /**
     * @param  array<string, ?array{heading: string, anchor: string}>  $sections  by the slug of the article
     */
    private function __construct(
        private array $sections,
    ) {}

    /**
     * A turn with no help article: the retrieval was off, it failed, or it found no chunk.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * The articles of the chunks that the retrieval put in the block. The chunks are in the sequence of their
     * similarity, so the first chunk of an article is its nearest chunk.
     */
    public static function ofRetrieved(RetrievedHelpArticlesData $retrieved): self
    {
        return self::ofChunks($retrieved->chunks);
    }

    /**
     * The articles of these chunks. The first chunk of an article in the list gives the section of the article, so
     * the caller gives the chunks with the nearest first.
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks
     */
    public static function ofChunks(array $chunks): self
    {
        $sections = [];

        foreach ($chunks as $found) {
            $slug = $found->chunk->article->slug;

            if (! array_key_exists($slug, $sections)) {
                $sections[$slug] = self::sectionOf($found);
            }
        }

        return new self($sections);
    }

    /**
     * The articles that the block of a stored prompt names, with no section.
     */
    public static function ofPrompt(string $prompt): self
    {
        return self::ofStored($prompt, []);
    }

    /**
     * The articles of a stored turn, with no section: the articles of the block of its stored prompt, and the
     * articles of each stored result of the search tool. A result of the tool has the form of the block, so one
     * reader serves the two.
     *
     * @param  array<int, string>  $searchResults  the text of each result of FindHelpArticles in the turn
     */
    public static function ofStored(string $prompt, array $searchResults): self
    {
        $slugs = array_merge(HelpArticlesBlock::slugs($prompt), ...array_values(array_map(HelpArticlesBlock::slugs(...), $searchResults)));

        return new self(array_fill_keys($slugs, null));
    }

    public function has(string $slug): bool
    {
        return array_key_exists($slug, $this->sections);
    }

    /**
     * @return ?array{heading: string, anchor: string}
     */
    public function section(string $slug): ?array
    {
        return $this->sections[$slug] ?? null;
    }

    /**
     * @return list<string>
     */
    public function slugs(): array
    {
        return array_keys($this->sections);
    }

    /**
     * @return ?array{heading: string, anchor: string}
     */
    private static function sectionOf(FoundHelpArticleChunkData $found): ?array
    {
        $heading = $found->chunk->heading;
        $anchor = $found->chunk->anchor;

        return $heading === null || $anchor === null ? null : ['heading' => $heading, 'anchor' => $anchor];
    }
}
