<?php

namespace Modules\Support\Enums;

/**
 * Which search found the chunks of a result (SearchHelpArticleChunks, ADR 0050 and ADR 0051).
 */
enum ChunkSearchOrigin: string
{
    /** The search by meaning: the vector of the question and the vectors of the chunks. */
    case Vector = 'vector';

    /** The two searches, merged into one list (ChunkSearchMode). Each chunk has its similarity, and it is not the order. */
    case Hybrid = 'hybrid';

    /** The keyword search, because the embedding provider failed. A chunk has a word of the question, and no similarity. */
    case Keyword = 'keyword';
}
