<?php

namespace Modules\Support\Data;

use Modules\Support\Enums\RetrievalStatus;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The chunks of the help articles that Oktopus retrieved for one question, before the prompt (RetrieveHelpArticles,
 * ADR 0034 and ADR 0037). The prompt gets them as a block of data (HelpArticlesBlock), and the log line of the
 * answer names their articles.
 */
class RetrievedHelpArticlesData
{
    use AsDTO;

    /** @var list<FoundHelpArticleChunkData> the chunks of the block: the found chunks, the nearest first, and then the parent text */
    public array $chunks = [];

    /** The chunks that the search found and that did not fit the maximum of the block. They are not in the prompt. */
    public int $not_fit = 0;

    /** The estimated tokens of the block, with its tags. */
    public int $estimated_tokens = 0;

    public RetrievalStatus $status = RetrievalStatus::Completed;

    /** True when the reranker was on and failed, so the order is the order of the search (ADR 0052). */
    public bool $rerank_failed = false;

    /** The tokens of the reranking, also when its scores came from the cache. */
    public int $rerank_tokens = 0;

    /** The milliseconds that the block of a message took: the embedding, the queries, and the reranking (ADR 0056). */
    public int $duration_ms = 0;

    /**
     * The sub-questions of a divided message with no chunk in the search (ADR 0053): no help article matches them.
     *
     * @var list<string>
     */
    public array $empty_parts = [];

    /**
     * The sub-questions of a divided message whose search failed. The other parts keep their chunks.
     *
     * @var list<string>
     */
    public array $failed_parts = [];

    /**
     * A result with no chunk and a status.
     */
    public static function without(RetrievalStatus $status): static
    {
        return static::fromArray(['status' => $status]);
    }

    /**
     * The slugs of the articles of the chunks in the block, each one time, in the sequence of their best chunk.
     *
     * @return list<string>
     */
    public function slugs(): array
    {
        return array_values(array_unique(array_map(fn (FoundHelpArticleChunkData $found): string => $found->chunk->article->slug, $this->chunks)));
    }

    /**
     * The count of the chunks of parent text in the block (AddParentText, ADR 0055).
     */
    public function parentChunks(): int
    {
        return count(array_filter($this->chunks, fn (FoundHelpArticleChunkData $found): bool => $found->is_parent_text));
    }

    /**
     * The similarity of the nearest chunk in the block, with 3 decimals. Null when the block has no chunk, and when the
     * keyword search found it.
     */
    public function firstSimilarity(): ?float
    {
        $similarity = ($this->chunks[0] ?? null)?->similarity;

        return $similarity === null ? null : round($similarity, 3);
    }

    /**
     * The score of the reranker for the first chunk in the block, with 3 decimals. Null when no reranker set the order.
     */
    public function firstScore(): ?float
    {
        $score = ($this->chunks[0] ?? null)?->score;

        return $score === null ? null : round($score, 3);
    }
}
