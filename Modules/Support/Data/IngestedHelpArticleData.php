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

    /** The requests to the AI provider. */
    public int $requests = 0;

    /** The input tokens that the AI provider counted for all requests. */
    public int $tokens = 0;

    /** The cost of all requests in USD. */
    public float $cost_usd = 0.0;
}
