<?php

namespace Modules\Support\Exceptions;

use Modules\Shared\Exceptions\HTTPException;
use Throwable;

/**
 * The AI provider did not answer in time, or the app could not reach it.
 */
class AiProviderTimeoutException extends HTTPException
{
    public int $status = 504;

    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The assistant did not answer in time. Try again.', previous: $previous);
    }
}
