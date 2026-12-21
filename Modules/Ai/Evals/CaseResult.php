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
     * @param  ?int  $firstTextMs  the time to the first text of the answer, for an eval that reads a stream: the eval measures it
     * @param  ?string  $invocationId  the id of the run of the agent: ai:context:show prints its steps
     * @param  ?int  $steps  the requests to the AI provider that the answer took
     * @param  ?int  $cacheReadTokens  the input tokens read from the prompt cache: a part of $inputTokens; null when the AI provider did not report it
     * @param  ?int  $cacheWriteTokens  the input tokens written to the prompt cache: a part of $inputTokens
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
        public readonly ?int $firstTextMs = null,
        public readonly ?string $invocationId = null,
        public readonly ?int $steps = null,
        public readonly ?int $cacheReadTokens = null,
        public readonly ?int $cacheWriteTokens = null,
    ) {}

    /**
     * An eval that reads the answer as a stream gives the time to its first text. Null when the answer has no text.
     * The id of the run and its steps link the case to the rows of the context inspector.
     *
     * @param  array<string, mixed>  $answer
     * @param  list<Check>  $checks
     */
    public static function scored(string $caseId, array $answer, array $checks, int $inputTokens, int $outputTokens, ?int $firstTextMs = null, ?string $invocationId = null, ?int $steps = null, ?int $cacheReadTokens = null, ?int $cacheWriteTokens = null): self
    {
        return new self($caseId, $answer, $checks, null, null, $inputTokens, $outputTokens, firstTextMs: $firstTextMs, invocationId: $invocationId, steps: $steps, cacheReadTokens: $cacheReadTokens, cacheWriteTokens: $cacheWriteTokens);
    }

    /**
     * The answer cost tokens also when the app refused it.
     */
    public static function notValid(string $caseId, string $reason, int $inputTokens, int $outputTokens, ?string $invocationId = null, ?int $steps = null, ?int $cacheReadTokens = null, ?int $cacheWriteTokens = null): self
    {
        return new self($caseId, null, [], $reason, null, $inputTokens, $outputTokens, invocationId: $invocationId, steps: $steps, cacheReadTokens: $cacheReadTokens, cacheWriteTokens: $cacheWriteTokens);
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
        return new self($this->caseId, $this->answer, $this->checks, $this->failureReason, $this->error, $this->inputTokens, $this->outputTokens, $durationMs, $this->costUsd, $this->firstTextMs, $this->invocationId, $this->steps, $this->cacheReadTokens, $this->cacheWriteTokens);
    }

    /**
     * The same result, with the cost of its request in USD.
     */
    public function withCost(float $costUsd): self
    {
        return new self($this->caseId, $this->answer, $this->checks, $this->failureReason, $this->error, $this->inputTokens, $this->outputTokens, $this->durationMs, $costUsd, $this->firstTextMs, $this->invocationId, $this->steps, $this->cacheReadTokens, $this->cacheWriteTokens);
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
