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
 * A turn has its articles from one of two places:
 *
 * - ofRetrieved(): the result of the retrieval, for an answer that the model wrote now. It has the sections.
 * - ofPrompt(): the stored prompt of an earlier turn, for the transcript. The block of a stored prompt has the slugs
 *   and not the rank of its chunks, so an article of a stored turn has no section.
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
        $sections = [];

        foreach ($retrieved->chunks as $found) {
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
        return new self(array_fill_keys(HelpArticlesBlock::slugs($prompt), null));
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
