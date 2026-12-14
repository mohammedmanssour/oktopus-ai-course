<?php

namespace Modules\Ai\Evals;

/**
 * What one case gave in one run. One of three things:
 *
 * - The model answered, and the eval scored each field that the case expects (scored()).
 * - The model answered, and the app refused the answer, so there is nothing to score (notValid()). The case
 *   is a failed case: a model that writes an answer the app cannot use is a model that is wrong.
 * - The AI provider did not answer (error()). The case is not scored, and the run says how many cases it
 *   lost. A run with errors does not decide a change.
 */
final class CaseResult
{
    /**
     * @param  list<Check>  $checks  one for each scored field of the case; empty when there is no answer to score
     * @param  ?string  $failureReason  why the app refused the answer
     * @param  ?string  $error  the error of the AI provider
     */
    private function __construct(
        public readonly string $caseId,
        public readonly array $checks,
        public readonly ?string $failureReason,
        public readonly ?string $error,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
    ) {}

    /**
     * @param  list<Check>  $checks
     */
    public static function scored(string $caseId, array $checks, int $inputTokens, int $outputTokens): self
    {
        return new self($caseId, $checks, null, null, $inputTokens, $outputTokens);
    }

    /**
     * The answer cost tokens also when the app refused it.
     */
    public static function notValid(string $caseId, string $reason, int $inputTokens, int $outputTokens): self
    {
        return new self($caseId, [], $reason, null, $inputTokens, $outputTokens);
    }

    public static function error(string $caseId, string $message): self
    {
        return new self($caseId, [], null, $message, 0, 0);
    }

    /**
     * True when the model answered: the case counts in the score, as a pass or a failure.
     */
    public function isScored(): bool
    {
        return $this->error === null;
    }

    /**
     * True when the model answered, the app accepted the answer, and each scored field is correct.
     */
    public function passed(): bool
    {
        return $this->isScored() && $this->failureReason === null && $this->failedChecks() === [];
    }

    /**
     * @return list<Check>
     */
    public function failedChecks(): array
    {
        return array_values(array_filter($this->checks, fn (Check $check): bool => ! $check->passed));
    }

    public function check(string $field): ?Check
    {
        foreach ($this->checks as $check) {
            if ($check->field === $field) {
                return $check;
            }
        }

        return null;
    }
}
