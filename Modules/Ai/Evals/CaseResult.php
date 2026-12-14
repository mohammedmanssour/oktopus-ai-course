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
     * @param  ?array<string, mixed>  $answer  what the model wrote, as the eval reads it; null when there is no answer to keep
     * @param  list<Check>  $checks  one for each scored field of the case; empty when there is no answer to score
     * @param  ?string  $failureReason  why the app refused the answer
     * @param  ?string  $error  the error of the AI provider
     * @param  int  $durationMs  the time of the request to the AI provider: the command measures it
     * @param  float  $costUsd  the cost of the request in USD, from the tokens and the prices of the model: the command calculates it
     */
    private function __construct(
        public readonly string $caseId,
        public readonly ?array $answer,
        public readonly array $checks,
        public readonly ?string $failureReason,
        public readonly ?string $error,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly int $durationMs = 0,
        public readonly float $costUsd = 0.0,
    ) {}

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<Check>  $checks
     */
    public static function scored(string $caseId, array $answer, array $checks, int $inputTokens, int $outputTokens): self
    {
        return new self($caseId, $answer, $checks, null, null, $inputTokens, $outputTokens);
    }

    /**
     * The answer cost tokens also when the app refused it.
     */
    public static function notValid(string $caseId, string $reason, int $inputTokens, int $outputTokens): self
    {
        return new self($caseId, null, [], $reason, null, $inputTokens, $outputTokens);
    }

    public static function error(string $caseId, string $message): self
    {
        return new self($caseId, null, [], null, $message, 0, 0);
    }

    /**
     * The same result, with the time that its request took.
     */
    public function withDuration(int $durationMs): self
    {
        return new self($this->caseId, $this->answer, $this->checks, $this->failureReason, $this->error, $this->inputTokens, $this->outputTokens, $durationMs, $this->costUsd);
    }

    /**
     * The same result, with the cost of its request in USD.
     */
    public function withCost(float $costUsd): self
    {
        return new self($this->caseId, $this->answer, $this->checks, $this->failureReason, $this->error, $this->inputTokens, $this->outputTokens, $this->durationMs, $costUsd);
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
