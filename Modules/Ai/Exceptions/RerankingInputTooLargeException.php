<?php

namespace Modules\Ai\Exceptions;

use InvalidArgumentException;

/**
 * A reranking request can be above a limit of the model (RerankingLimits), so RerankTexts does not send it. A retry
 * cannot correct it. The caller keeps its own order, or sends fewer or shorter documents.
 */
class RerankingInputTooLargeException extends InvalidArgumentException
{
    public static function forLimit(string $what, int $count, int $limit, string $unit = 'tokens'): self
    {
        return new self(sprintf('%s can have up to %s %s, and the reranking model takes %s.', $what, number_format($count), $unit, number_format($limit)));
    }
}
