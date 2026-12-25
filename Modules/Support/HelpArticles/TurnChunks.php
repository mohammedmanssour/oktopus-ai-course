<?php

namespace Modules\Support\HelpArticles;

use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;

/**
 * The chunks of the help articles that one run of SupportAgent got, from the two ways of retrieval (ADR 0042):
 *
 * - The block: the chunks that code retrieved before the prompt, with the words of the user (RetrieveHelpArticles).
 * - The searches: the chunks that the model found with the search tool (FindHelpArticles), with its own words.
 *
 * One object is made for one run. The action that builds the agent makes it from the block, the agent gives it to
 * the search tool, and the tool adds the chunks of each search. After the run, the action reads the articles of the
 * turn from it (articles()). So the check of a source (AnswerSources, ADR 0041) knows each chunk that the model got,
 * and a source from a search is shown as a source from the block is.
 *
 * The object also counts the searches of the run. The SDK can build the tools of an agent more than one time in a
 * run, so the count cannot be in the tool. A search that failed and a search with no result count too: each one was
 * a request, and each one is a step.
 *
 * The object changes during the run, so it is not a value. Do not keep it after the run, and do not share it between
 * two runs.
 */
final class TurnChunks
{
    /** @var list<list<FoundHelpArticleChunkData>> the chunks of each search of the run, in the sequence of the searches */
    private array $searches = [];

    /**
     * @param  list<FoundHelpArticleChunkData>  $block  the chunks of the block, the nearest first
     */
    private function __construct(
        private readonly array $block,
    ) {}

    /**
     * A run with no block: the retrieval was off, it failed, or it found no chunk.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * A run whose prompt has the block of these chunks.
     */
    public static function ofRetrieved(RetrievedHelpArticlesData $retrieved): self
    {
        return new self($retrieved->chunks);
    }

    /**
     * Records one search of the model, with the chunks of its result. A search that failed, and a search that found
     * nothing, has no chunk.
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks  the nearest first
     */
    public function addSearch(array $chunks = []): void
    {
        $this->searches[] = $chunks;
    }

    /**
     * The count of the searches of the run.
     */
    public function searches(): int
    {
        return count($this->searches);
    }

    /**
     * The articles of the turn, for the check of a source: each article that has a chunk in the block or in the
     * result of a search. The section of an article is the section of its chunk with the highest similarity.
     */
    public function articles(): TurnArticles
    {
        $chunks = [...$this->block, ...array_merge([], ...$this->searches)];

        usort($chunks, fn (FoundHelpArticleChunkData $a, FoundHelpArticleChunkData $b): int => $b->similarity <=> $a->similarity);

        return TurnArticles::ofChunks($chunks);
    }

    /**
     * The slugs of the articles that the searches found, each one time, in the sequence of the searches. An eval and
     * the log line of an answer read them.
     *
     * @return list<string>
     */
    public function foundSlugs(): array
    {
        return array_values(array_unique(array_map(
            fn (FoundHelpArticleChunkData $found): string => $found->chunk->article->slug,
            array_merge([], ...$this->searches),
        )));
    }
}
