<?php

namespace Modules\Support\Enums;

/**
 * Which search found the chunks of a result (SearchHelpArticleChunks, ADR 0050).
 */
enum ChunkSearchOrigin: string
{
    /** The search by meaning: the vector of the question and the vectors of the chunks. */
    case Vector = 'vector';

    /** The keyword search, because the embedding provider failed. A chunk has a word of the question, and no similarity. */
    case Keyword = 'keyword';
}
