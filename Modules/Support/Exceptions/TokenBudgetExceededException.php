<?php

namespace Modules\Support\Exceptions;

use Modules\Shared\Exceptions\HTTPException;

/**
 * The questions of the user used the daily token budget. The model got no request.
 */
class TokenBudgetExceededException extends HTTPException
{
    public int $status = 429;

    public function __construct()
    {
        parent::__construct('You reached the limit of questions for today. Try again after '.today()->addDay()->toIso8601String().'.');
    }

    /**
     * @return array<string, int>
     */
    public function getHeaders(): array
    {
        return ['Retry-After' => (int) now()->diffInSeconds(today()->addDay())];
    }
}
