<?php

namespace Modules\Support\HelpArticles;

use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\TurnSearchData;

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
 * The object holds the budget of the turn (ADR 0043). The block and the searches share one maximum of chunks
 * (`support.articles.turn.max_chunks`) and one maximum of estimated tokens (`support.articles.turn.max_tokens`):
 *
 * - A chunk that the turn already has is not sent again. The two texts would be in each later step.
 * - A new chunk goes in when it fits the budget, the nearest first. A chunk that does not fit is left out whole and
 *   counted, and the next chunk gets its chance, as in the block.
 *
 * The block is in the prompt before the first search, so it is counted and never cut here. Its own maximum
 * (`support.articles.context`) is not above the budget of the turn: a test holds it.
 *
 * Parent text of the block (AddParentText, ADR 0055) counts in the maximum of tokens and not in the maximum of chunks. A long
 * article can have 8 chunks, and they would take the room of a search of the model. The tokens are the real limit.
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
    /** @var list<TurnSearchData> the result of each search of the run, in the sequence of the searches */
    private array $searches = [];

    /** The searches that code made for a tool result (ADR 0044). They are in the list above, and the model did not make them. */
    private int $byCode = 0;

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
     * The most chunks of one turn.
     */
    public static function maxChunks(): int
    {
        return (int) config('support.articles.turn.max_chunks');
    }

    /**
     * The most estimated tokens of the chunks of one turn, with the tags of their articles.
     */
    public static function maxTokens(): int
    {
        return (int) config('support.articles.turn.max_tokens');
    }

    /**
     * Records one search of the model, and gives the chunks that the model gets: the chunks that the turn does not
     * have, as many as the budget of the turn can hold. A search that failed, and a search that found nothing, has no
     * chunk.
     *
     * A search that code made for a tool result has the same budget, and it is not a search of the model (ADR 0044).
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks  the nearest first
     */
    public function addSearch(array $chunks = [], bool $byCode = false): TurnSearchData
    {
        $this->byCode += (int) $byCode;

        $held = array_flip(array_map(self::key(...), $this->sent()));
        $count = count(array_filter($this->sent(), fn (FoundHelpArticleChunkData $found): bool => ! $found->is_parent_text));
        $tokens = $this->tokens();
        $new = $repeated = [];
        $leftOut = 0;

        foreach ($chunks as $found) {
            if (isset($held[self::key($found)])) {
                $repeated[] = $found;
            } elseif ($count + count($new) < self::maxChunks() && $tokens + RetrieveHelpArticles::estimatedTokens([...$new, $found]) <= self::maxTokens()) {
                $new[] = $found;
            } else {
                $leftOut++;
            }
        }

        return $this->searches[] = TurnSearchData::fromArray(['new' => $new, 'repeated' => $repeated, 'left_out' => $leftOut]);
    }

    /**
     * The count of the searches that the model made in the run.
     */
    public function searches(): int
    {
        return count($this->searches) - $this->byCode;
    }

    /**
     * The estimated tokens of the chunks that the model got: the block, and the new chunks of each search.
     */
    public function tokens(): int
    {
        return array_sum(array_map(
            fn (array $chunks): int => $chunks === [] ? 0 : RetrieveHelpArticles::estimatedTokens($chunks),
            [$this->block, ...array_map(fn (TurnSearchData $search): array => $search->new, $this->searches)],
        ));
    }

    /**
     * The count of the chunks that a search found and that the turn already had. Without the budget, the model gets
     * each of them two times.
     */
    public function repeated(): int
    {
        return array_sum(array_map(fn (TurnSearchData $search): int => count($search->repeated), $this->searches));
    }

    /**
     * The count of the new chunks that did not fit the budget of the turn.
     */
    public function leftOut(): int
    {
        return array_sum(array_map(fn (TurnSearchData $search): int => $search->left_out, $this->searches));
    }

    /**
     * The chunks of the turn by their place, each as the slug of its article and its position in the article:
     * "when-the-driver-cancels#0". The first list is the block, and each next list has the new chunks of one search,
     * the nearest first. An eval stores it, so a wrong answer shows which text the model had, and where.
     *
     * @return list<list<string>>
     */
    public function places(): array
    {
        return array_map(
            fn (array $chunks): array => array_map(fn (FoundHelpArticleChunkData $found): string => $found->chunk->article->slug.'#'.$found->chunk->position, $chunks),
            [$this->block, ...array_map(fn (TurnSearchData $search): array => $search->new, $this->searches)],
        );
    }

    /**
     * The articles of the turn, for the check of a source: each article that has a chunk in the block or in the
     * result of a search. The section of an article is the section of its chunk with the highest similarity. A
     * repeated chunk counts with the similarity of its search: the model has its text.
     *
     * With the reranker, the score replaces the similarity (ADR 0052): the chunk with the best score answers best.
     *
     * A chunk of the keyword search has no similarity (ADR 0050), and a chunk has no score when the reranker failed for its
     * search. When some chunks of the turn have the number and others do not, the sequence decides: the block, then each
     * search, each with its best chunk first.
     *
     * Parent text (ADR 0055) is not in the list: no search found it, so it gives no section. Its article is always there,
     * because the best chunk of the block is of the same article.
     */
    public function articles(): TurnArticles
    {
        $chunks = array_values(array_filter([...$this->block, ...$this->found()], fn (FoundHelpArticleChunkData $found): bool => ! $found->is_parent_text));

        $rank = array_any($chunks, fn (FoundHelpArticleChunkData $found): bool => $found->score !== null)
            ? fn (FoundHelpArticleChunkData $found): ?float => $found->score
            : fn (FoundHelpArticleChunkData $found): ?float => $found->similarity;

        if (array_all($chunks, fn (FoundHelpArticleChunkData $found): bool => $rank($found) !== null)) {
            usort($chunks, fn (FoundHelpArticleChunkData $a, FoundHelpArticleChunkData $b): int => $rank($b) <=> $rank($a));
        }

        return TurnArticles::ofChunks($chunks);
    }

    /**
     * The slugs of the articles that the searches found, each one time, in the sequence of the searches: the articles
     * of the new chunks and of the repeated chunks of each search. An eval and the log line of an answer read them.
     *
     * @return list<string>
     */
    public function foundSlugs(): array
    {
        return array_values(array_unique(array_map(
            fn (FoundHelpArticleChunkData $found): string => $found->chunk->article->slug,
            $this->found(),
        )));
    }

    /**
     * The chunks that the model got as text, each one time.
     *
     * @return list<FoundHelpArticleChunkData>
     */
    private function sent(): array
    {
        return array_merge($this->block, ...array_map(fn (TurnSearchData $search): array => $search->new, $this->searches));
    }

    /**
     * The chunks that the searches found and that the model has: new and repeated.
     *
     * @return list<FoundHelpArticleChunkData>
     */
    private function found(): array
    {
        return array_merge([], ...array_map(fn (TurnSearchData $search): array => [...$search->new, ...$search->repeated], $this->searches));
    }

    /**
     * The identity of a chunk in one turn: its article and its position in the article.
     */
    private static function key(FoundHelpArticleChunkData $found): string
    {
        return $found->chunk->help_article_id.'#'.$found->chunk->position;
    }
}
