<?php

namespace Modules\Support\Enums;

/**
 * Why a run of a conversation script ended before its last turn.
 */
enum ConversationStop: string
{
    /** The context of the next turn is above the context limit: the chat route answers 409 (ADR 0022). */
    case Full = 'conversation_full';

    /** The user used the daily token budget: the chat route answers 429. */
    case TokenBudget = 'token_budget';

    /** The AI provider did not answer, or it refused the request. */
    case ProviderError = 'provider_error';

    /** The caller stopped the run after a turn: the cost limit of a command or of an eval. */
    case Caller = 'caller';
}
