<?php

namespace Modules\Ai\Context;

/**
 * What CompactConversation removed from each step in this request or this job: the characters of the history that
 * the step did not send, and the last turn that the summary of the step covers.
 *
 * A middleware changes a step, and the step does not say what it was before. The context inspector reads the
 * numbers here, as it reads LimitedRuns. The container holds one object for each request or job (a scoped binding),
 * so a worker of Octane does not keep the steps of an earlier request.
 */
final class CompactedSteps
{
    /** @var array<string, array<int, array{removed: int, summaryThroughTurn: ?int}>> by the invocation id and the number of the step */
    private array $steps = [];

    /**
     * @param  int  $step  the number of the step, from 0
     * @param  int  $removedCharacters  the characters of the history that the step does not send
     * @param  ?int  $summaryThroughTurn  the last turn that the summary covers; null for a step without a summary
     */
    public function record(?string $invocationId, int $step, int $removedCharacters, ?int $summaryThroughTurn): void
    {
        if ($invocationId !== null) {
            $this->steps[$invocationId][$step] = ['removed' => $removedCharacters, 'summaryThroughTurn' => $summaryThroughTurn];
        }
    }

    /**
     * The characters that compaction removed from this step of the run. Zero for a step that it did not change.
     */
    public function removedCharacters(?string $invocationId, int $step): int
    {
        return $invocationId === null ? 0 : ($this->steps[$invocationId][$step]['removed'] ?? 0);
    }

    /**
     * The last turn that the summary of this step of the run covers, or null.
     */
    public function summaryThroughTurn(?string $invocationId, int $step): ?int
    {
        return $invocationId === null ? null : ($this->steps[$invocationId][$step]['summaryThroughTurn'] ?? null);
    }
}
