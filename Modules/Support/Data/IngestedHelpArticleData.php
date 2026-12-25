<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The result of the ingestion of one help article (IngestHelpArticle): what was written, and what the requests cost.
 */
class IngestedHelpArticleData
{
    use AsDTO;

    public string $slug;

    /** The chunks that the chunker made from the article. */
    public int $chunks = 0;

    /**
     * True when the chunks were written. False when the article changed or was deleted during the request: nothing
     * was written, and the ingestion of the new text writes the chunks.
     */
    public bool $written = false;

    /** The texts whose vector came from a stored chunk of the article. */
    public int $kept = 0;

    /** The texts that went to the AI provider. The texts that are not in $kept and not here came from the cache. */
    public int $embedded = 0;

    /** The requests to the AI provider. */
    public int $requests = 0;

    /** The input tokens that the AI provider counted for all requests. */
    public int $tokens = 0;

    /** The cost of all requests in USD. */
    public float $cost_usd = 0.0;
}
