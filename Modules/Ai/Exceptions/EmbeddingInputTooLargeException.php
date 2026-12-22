<?php

namespace Modules\Ai\Exceptions;

use InvalidArgumentException;
use Modules\Ai\Support\EmbeddingLimits;

/**
 * A text or a request is above a limit of the embedding model (EmbeddingLimits), so EmbedTexts does not send it.
 * The AI provider refuses it each time, or cuts the text silently: a retry cannot correct it. Divide the text,
 * or send fewer texts in one request.
 */
class EmbeddingInputTooLargeException extends InvalidArgumentException
{
    public static function forText(int $index, int $maxTokens, int $limit): self
    {
        return new self(sprintf(
            'The text at index %d can have up to %s tokens, and the embedding model takes %s. Divide the text before its embedding.',
            $index,
            number_format($maxTokens),
            number_format($limit),
        ));
    }

    public static function forRequest(int $texts, int $maxTokens, EmbeddingLimits $limits): self
    {
        return new self(sprintf(
            'The request has %s texts with up to %s tokens, and one request takes %s texts and %s tokens. Send the texts in batches.',
            number_format($texts),
            number_format($maxTokens),
            number_format($limits->maxRequestTexts),
            number_format($limits->maxRequestTokens),
        ));
    }
}
