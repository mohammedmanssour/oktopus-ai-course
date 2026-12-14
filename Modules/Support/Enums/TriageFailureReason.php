<?php

namespace Modules\Support\Enums;

/**
 * Why the app did not accept the answer of the model as a triage.
 */
enum TriageFailureReason: string
{
    /** The answer reached the output limit, so its JSON is cut. The SDK gives an empty array. */
    case Cut = 'cut';

    /** The AI provider stopped the answer and refused to write it. The SDK gives an empty array. */
    case Refused = 'refused';

    /** The answer does not obey the rules of the output schema: a key is missing, or a value is outside a limit. */
    case NotValid = 'not_valid';

    /** The answer has an amount that is not in the text of the support request. */
    case InventedAmount = 'invented_amount';
}
