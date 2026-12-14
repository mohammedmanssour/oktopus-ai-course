<?php

namespace Modules\Support\Data;

use Modules\Support\Enums\AmountLabel;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One amount of money that the writer of a support request states. It is the word of the writer, not a
 * record of Oktopus.
 */
class AmountData
{
    use AsDTO;

    /** The amount in the minor unit of the currency: 90.40 AED is 9040. */
    public int $value;

    /** The ISO 4217 code of the currency. Null when the writer names no currency. */
    public ?string $currency;

    public AmountLabel $label;
}
