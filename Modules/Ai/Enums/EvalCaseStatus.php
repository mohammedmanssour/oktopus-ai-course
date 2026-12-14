<?php

namespace Modules\Ai\Enums;

use Modules\Ai\Evals\CaseResult;

/**
 * What one case gave in one run, as the table eval_case_results stores it. The first three are scored cases;
 * an error is not.
 */
enum EvalCaseStatus: string
{
    /** The app accepted the answer, and each scored field is correct. */
    case Passed = 'passed';

    /** The app accepted the answer, and one scored field or more is wrong. */
    case Failed = 'failed';

    /** The app refused the answer: cut, refused by the AI provider, or against the rules of the schema. */
    case NotValid = 'not_valid';

    /** The AI provider did not answer. The case is not scored. */
    case Error = 'error';

    public static function of(CaseResult $result): self
    {
        return match (true) {
            $result->error !== null => self::Error,
            $result->failureReason !== null => self::NotValid,
            $result->passed() => self::Passed,
            default => self::Failed,
        };
    }
}
