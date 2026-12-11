<?php

namespace Modules\Support\Exceptions;

use Modules\Shared\Exceptions\HTTPException;
use Throwable;

/**
 * The AI provider refused the request or failed. The user never sees what the AI provider said: that text
 * is in the previous exception, for the log.
 */
class AiProviderUnavailableException extends HTTPException
{
    public int $status = 503;

    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The assistant is unavailable. Try again later.', previous: $previous);
    }
}
