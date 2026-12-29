<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Enums\ParentTextMode;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;

/**
 * Adds parent text to a block (ADR 0055): the text around the best chunk, from the same article. A small chunk is good to
 * search with, because it has one subject. The answer can need the section before it or after it.
 *
 * ParentTextMode selects the text: nothing, the two neighbours, or the complete article.
 *
 * - Only the first chunk of the block brings text. It is the best match. The text around a chunk at a later place is
 *   usually about a different subject.
 * - The found chunks are in the block first. Parent text gets only the room that is left below
 *   `support.articles.context.max_tokens`, so it never removes a match, and a chunk is never cut.
 * - The query has the access rule of the search, readableIn(). An admin can make an article a policy between two
 *   ingestions, and its chunks must then not enter the prompt of a rider by this way.
 * - The query reads the chunks of the ingestion that made the best chunk. An ingestion deletes the rows of an article and
 *   inserts new ones. When it ran after the search, the positions are of a different text, and the block stays as it is.
 *
 * A chunk of parent text has no similarity and no score, and `is_parent_text` is true. The search did not find it, so it gives
 * no section to a source (TurnChunks::articles()).
 */
class AddParentText
{
    use AsFake,
        AsObject;

    public function handle(Channel $channel, RetrievedHelpArticlesData $retrieved): RetrievedHelpArticlesData
    {
        $mode = ParentTextMode::configured();

        if ($mode === ParentTextMode::None || $retrieved->chunks === []) {
            return $retrieved;
        }

        $best = $retrieved->chunks[0]->chunk;
        $others = $this->others($channel, $best, $retrieved->chunks, $mode);
        $chunks = [...$retrieved->chunks, ...$others];

        if ($mode === ParentTextMode::Neighbours || ! self::fits($chunks)) {
            $chunks = $this->withNeighbours($retrieved->chunks, $best, $others);
        }

        $with = clone $retrieved;
        $with->chunks = $chunks;
        $with->estimated_tokens = RetrieveHelpArticles::estimatedTokens($chunks);

        return $with;
    }

    /**
     * The chunks of the article that the block does not have, in the sequence of the article. In the mode `neighbours`, only
     * the ones next to the best chunk.
     *
     * @param  list<FoundHelpArticleChunkData>  $found
     * @return list<FoundHelpArticleChunkData>
     */
    private function others(Channel $channel, HelpArticleChunk $best, array $found, ParentTextMode $mode): array
    {
        $held = array_map(
            fn (FoundHelpArticleChunkData $chunk): int => $chunk->chunk->position,
            array_filter($found, fn (FoundHelpArticleChunkData $chunk): bool => $chunk->chunk->help_article_id === $best->help_article_id),
        );

        return HelpArticleChunk::query()
            ->readableIn($channel)
            ->searchable()
            ->where('help_article_id', $best->help_article_id)
            ->whereIn('article_hash', HelpArticleChunk::query()->whereKey($best->id)->select('article_hash'))
            ->whereNotIn('position', $held)
            ->when($mode === ParentTextMode::Neighbours, fn ($query) => $query->whereBetween('position', [$best->position - 1, $best->position + 1]))
            ->orderBy('position')
            ->get(['id', 'help_article_id', 'position', 'content', 'audience', 'heading', 'anchor', 'section_position'])
            ->toBase()
            ->pipe(fn (Collection $chunks): array => array_values($chunks->map(fn (HelpArticleChunk $chunk): FoundHelpArticleChunkData => FoundHelpArticleChunkData::fromArray([
                'chunk' => $chunk->setRelation('article', $best->article),
                'is_parent_text' => true,
            ]))->all()));
    }

    /**
     * The found chunks with the neighbours that fit. The chunk after the best one gets its chance first: a reader of an article
     * goes on to the next step.
     *
     * @param  list<FoundHelpArticleChunkData>  $found
     * @param  list<FoundHelpArticleChunkData>  $others
     * @return list<FoundHelpArticleChunkData>
     */
    private function withNeighbours(array $found, HelpArticleChunk $best, array $others): array
    {
        $chunks = $found;

        foreach ([$best->position + 1, $best->position - 1] as $position) {
            $neighbour = array_find($others, fn (FoundHelpArticleChunkData $other): bool => $other->chunk->position === $position);

            if ($neighbour !== null && self::fits([...$chunks, $neighbour])) {
                $chunks[] = $neighbour;
            }
        }

        return $chunks;
    }

    /**
     * @param  list<FoundHelpArticleChunkData>  $chunks
     */
    private static function fits(array $chunks): bool
    {
        return RetrieveHelpArticles::estimatedTokens($chunks) <= RetrieveHelpArticles::maxTokens();
    }
}
