<?php

namespace Modules\Support\Exceptions;

use Illuminate\Http\JsonResponse;
use Modules\Shared\Exceptions\HTTPException;

/**
 * A run of the conversation is in progress (ConversationLock, ADR 0026). The model got no request.
 *
 * The client waits for the end of the answer that it reads, or sends the question again after it. So the response
 * has its own status, 409, and a code that the client reads.
 */
class ConversationBusyException extends HTTPException
{
    public const string Code = 'conversation_busy';

    public int $status = 409;

    public function __construct()
    {
        parent::__construct('An answer in this conversation is not complete yet. Wait for it, then send your question again.');
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'code' => self::Code], $this->status);
    }
}
