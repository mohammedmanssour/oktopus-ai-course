<?php

namespace Modules\Ai\Context;

/**
 * An estimate of the input tokens of a step, from the characters of its parts, before the request.
 *
 * The AI provider gives the tokens of a step after the step, and the SDK has no token count. Before a request,
 * Oktopus has characters. A token is not a fixed count of characters: the text of the instructions and of the
 * messages has more characters for each token than a tool result, which is a table of ids, dates, and amounts.
 * So the estimate has one ratio for text and one for tool results (inspector.characters_per_token), and it adds a
 * margin (inspector.estimate_margin), so that it is not below the real count.
 *
 * Use it for a decision before a request, such as the context limit of a conversation. The real count of a step
 * is in its usage, and the context inspector stores it.
 */
final class ContextEstimate
{
    public static function tokens(ContextSizes $sizes): int
    {
        $tokens = $sizes->textCharacters() / (float) config('inspector.characters_per_token.text')
            + $sizes->toolResultCharacters() / (float) config('inspector.characters_per_token.tool_results');

        return (int) ceil($tokens * (1 + (float) config('inspector.estimate_margin')));
    }
}
