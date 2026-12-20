<?php

namespace Modules\Ai\Context;

/**
 * The steps that LimitContext limited in this request or this job: the run and the number of the step.
 *
 * A middleware changes a step, and the response of the run does not say so. The answer of a limited run is not
 * complete, and the row of the context inspector marks the step, so the two read it here. The container holds one
 * object for each request or job (a scoped binding), so a worker of Octane does not keep the runs of an earlier
 * request.
 */
final class LimitedRuns
{
    /** @var array<string, list<int>> the numbers of the limited steps, from 0, by the invocation id of the run */
    private array $steps = [];

    public function mark(?string $invocationId, int $step): void
    {
        if ($invocationId !== null) {
            $this->steps[$invocationId][] = $step;
        }
    }

    /**
     * True when a step of the run was limited.
     */
    public function has(?string $invocationId): bool
    {
        return $invocationId !== null && isset($this->steps[$invocationId]);
    }

    /**
     * True when this step of the run was limited.
     *
     * @param  int  $step  the number of the step, from 0
     */
    public function hasStep(?string $invocationId, int $step): bool
    {
        return $invocationId !== null && in_array($step, $this->steps[$invocationId] ?? [], true);
    }
}
