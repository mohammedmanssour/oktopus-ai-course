<?php

namespace Modules\Support\Data;

use Modules\Support\Models\HelpArticleChunk;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One result of a search of the chunks of the help articles: the chunk, and its similarity to the question. The
 * place of the result in its list is its rank: a chunk of the keyword search has no similarity (ADR 0050), and a
 * reranker can put a chunk with a lower similarity first (ADR 0052).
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

    /** The score of the reranker for the question and the chunk (ADR 0052). Null when no reranker set the order. */
    public ?float $score = null;

    /**
     * True for parent text (AddParentText, ADR 0055): the search did not find this chunk. It is in the block because it is
     * near the best chunk in the same article, so it has no similarity and no score.
     */
    public bool $is_parent_text = false;
}
