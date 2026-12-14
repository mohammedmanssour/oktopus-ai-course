<?php

namespace Modules\Ai\Enums;

/**
 * What one case of an eval gave in one run.
 */
enum CaseStatus: string
{
    /** The model answered, the app accepted the answer, and the result has one score for each scored field. A field can fail. */
    case Accepted = 'accepted';

    /** The model answered, and the app refused the answer. The case is a failed case. */
    case NotValid = 'not_valid';

    /** The AI provider did not answer. The case does not count in the score. */
    case Error = 'error';
}
