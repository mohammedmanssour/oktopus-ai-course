<?php

namespace Modules\Ai\Enums;

use Modules\Ai\Evals\CaseResult;

/**
 * What one case gave in one run, as the table eval_case_results stores it. A result has one of three statuses
 * (CaseStatus). The table divides the accepted answers into two, passed and failed, so a query finds the
 * cases that did not pass. The first three count in the score; an error does not.
 */
enum EvalCaseStatus: string
{
    /** The app accepted the answer, and each scored field is correct. */
    case Passed = 'passed';

    /** The app accepted the answer, and one scored field or more is wrong. */
    case Failed = 'failed';

    /** The app refused the answer: cut, refused by the AI provider, or against the rules of the schema. */
    case NotValid = 'not_valid';

    /** The AI provider did not answer. The case does not count in the score. */
    case Error = 'error';

    public static function of(CaseResult $result): self
    {
        return match ($result->status()) {
            CaseStatus::Error => self::Error,
            CaseStatus::NotValid => self::NotValid,
            CaseStatus::Accepted => $result->passed() ? self::Passed : self::Failed,
        };
    }
}
