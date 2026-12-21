<?php

namespace Modules\Ai\Evals;

use Modules\Ai\Enums\CaseStatus;

/**
 * What the task of an eval gives for one case. A task makes an output with one of three named constructors, one
 * for each status (CaseStatus):
 *
 * - of(): the model answered, and the app accepted the answer. The scorers compare the value with the expected
 *   values of the case.
 * - notValid(): the model answered, and the app refused the answer, so there is no value to score. The case is a
 *   failed case: a model that writes an answer the app cannot use is a model that is wrong.
 * - error(): the AI provider did not answer. The case does not count in the score, and the run says how many
 *   cases it lost. A run with errors does not decide a change.
 */
final class Output
{
    /**
     * @param  ?array<string, mixed>  $value  the value of each field in the answer of the model, in the form of the dataset; null when there is no answer to score
     * @param  ?string  $failureReason  why the app refused the answer, for the status NotValid
     * @param  ?string  $error  the error of the AI provider, for the status Error
     * @param  ?int  $firstTextMs  the time to the first text of the answer, for an eval that reads a stream: the task measures it
     * @param  ?string  $invocationId  the id of the run of the agent: ai:context:show prints its steps
     * @param  ?int  $steps  the requests to the AI provider that the answer took
     * @param  ?int  $cacheReadTokens  the input tokens read from the prompt cache: a part of $inputTokens; null when the AI provider did not report it
     * @param  ?int  $cacheWriteTokens  the input tokens written to the prompt cache: a part of $inputTokens
     */
    private function __construct(
        public readonly CaseStatus $status,
        public readonly ?array $value,
        public readonly ?string $failureReason,
        public readonly ?string $error,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly ?int $firstTextMs = null,
        public readonly ?string $invocationId = null,
        public readonly ?int $steps = null,
        public readonly ?int $cacheReadTokens = null,
        public readonly ?int $cacheWriteTokens = null,
    ) {}

    /**
     * The model answered, and the app accepted the answer. A task that reads the answer as a stream gives the time
     * to its first text. Null when the answer has no text. The id of the run and its steps link the case to the rows
     * of the context inspector. The two cache counts are parts of the input tokens.
     *
     * @param  array<string, mixed>  $value  the value of each field in the answer of the model, in the form of the dataset
     */
    public static function of(array $value, int $inputTokens, int $outputTokens, ?int $firstTextMs = null, ?string $invocationId = null, ?int $steps = null, ?int $cacheReadTokens = null, ?int $cacheWriteTokens = null): self
    {
        return new self(CaseStatus::Accepted, $value, null, null, $inputTokens, $outputTokens, $firstTextMs, $invocationId, $steps, $cacheReadTokens, $cacheWriteTokens);
    }

    /**
     * The model answered, and the app refused the answer. The answer cost tokens also.
     *
     * @param  string  $reason  why the app refused the answer
     */
    public static function notValid(string $reason, int $inputTokens, int $outputTokens, ?string $invocationId = null, ?int $steps = null, ?int $cacheReadTokens = null, ?int $cacheWriteTokens = null): self
    {
        return new self(CaseStatus::NotValid, null, $reason, null, $inputTokens, $outputTokens, invocationId: $invocationId, steps: $steps, cacheReadTokens: $cacheReadTokens, cacheWriteTokens: $cacheWriteTokens);
    }

    /**
     * The AI provider did not answer.
     *
     * @param  string  $message  the error of the AI provider
     */
    public static function error(string $message): self
    {
        return new self(CaseStatus::Error, null, null, $message, 0, 0);
    }
}
