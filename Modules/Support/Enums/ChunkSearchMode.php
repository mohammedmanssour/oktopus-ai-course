<?php

namespace Modules\Support\Enums;

/**
 * Which searches run for a question when the embedding provider works (SearchHelpArticleChunks, ADR 0051). When it
 * fails, the keyword search is the fallback in each mode (ADR 0050).
 */
enum ChunkSearchMode: string
{
    /** The vector search only. */
    case Vector = 'vector';

    /** The vector search and the keyword search for each question, with each word of the question. */
    case HybridAll = 'hybrid_all';

    /** The vector search, and a search of the exact terms for a question that has one (ExactTerms). */
    case HybridExact = 'hybrid_exact';

    /**
     * The mode of the configuration. A value that is not a mode is an error of the deployment, so it throws.
     */
    public static function configured(): self
    {
        return self::from((string) config('support.articles.search.mode'));
    }
}
