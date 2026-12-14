<?php

namespace Modules\Ai\Exceptions;

use RuntimeException;

/**
 * The price table (Modules/Ai/config/prices.php) has no price for a model. A cost that cannot be calculated is
 * an error, not a zero: a zero would hide the cost of a run.
 */
class ModelPriceUnknownException extends RuntimeException
{
    public static function forModel(string $model): self
    {
        return new self(sprintf('No price is known for the model %s. Add it to Modules/Ai/config/prices.php with the date you read it.', $model));
    }
}
