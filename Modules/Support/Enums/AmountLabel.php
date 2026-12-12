<?php

namespace Modules\Support\Enums;

/**
 * What the writer of a support request says an amount is. It is the word of the writer, not a record of Oktopus.
 *
 * The cases are the permitted values of the output schema of SupportRequestTriageAgent.
 */
enum AmountLabel: string
{
    case Estimate = 'estimate';
    case FinalFare = 'final_fare';
    case Payment = 'payment';
    case Refund = 'refund';
    case Other = 'other';
}
