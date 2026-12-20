<?php

namespace Modules\Support\Exceptions;

use Illuminate\Http\JsonResponse;
use Modules\Shared\Exceptions\HTTPException;

/**
 * The context of the next turn of the conversation is above the context limit (ADR 0022). The model got no
 * request.
 *
 * "The conversation is full" is a state, not an error of the server and not the daily token budget. So the
 * response has its own status, 409, and a code that the client reads. The message tells the user what to do. A new
 * conversation starts with no history, so the user can ask again at once.
 */
class ConversationFullException extends HTTPException
{
    public const string Code = 'conversation_full';

    public int $status = 409;

    public function __construct()
    {
        parent::__construct('This conversation is full. Start a new conversation to ask your next question.');
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'code' => self::Code], $this->status);
    }
}
