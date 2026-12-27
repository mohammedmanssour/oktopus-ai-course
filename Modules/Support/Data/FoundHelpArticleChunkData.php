<?php

namespace Modules\Support\Data;

use Modules\Support\Models\HelpArticleChunk;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One result of a search of the chunks of the help articles: the chunk, and its similarity to the question. The
 * place of the result in its list is its rank: a chunk of the keyword search has no similarity (ADR 0050).
 */
class FoundHelpArticleChunkData
{
    use AsDTO;

    /** The chunk, without its vector, and with its article. */
    public HelpArticleChunk $chunk;

    /**
     * The similarity of the vector of the chunk to the vector of the question: 1 minus the cosine distance. Null for a
     * chunk of the keyword search.
     */
    public ?float $similarity = null;
}
