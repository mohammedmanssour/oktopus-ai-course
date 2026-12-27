<?php

namespace Modules\Support\Exceptions;

use Modules\Shared\Exceptions\HTTPException;
use Throwable;

/**
 * The search of the help articles could not embed the question: the AI provider failed, refused, or did not answer
 * in time. The keyword search then found nothing too (ADR 0050). An empty list would say that no article exists, and
 * nobody knows that, so the search fails.
 * The text of the provider is in the previous exception, for the log.
 */
class HelpArticleSearchUnavailableException extends HTTPException
{
    public int $status = 503;

    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The search of help articles is unavailable. Try again later.', previous: $previous);
    }
}
