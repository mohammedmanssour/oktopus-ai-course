<?php

namespace Modules\Ai\Evals;

use Closure;
use Illuminate\Support\Collection;

/**
 * The settings of one run of an eval, before it starts. EvalRunner::prepare() makes it, each method adds one
 * setting, and run() starts the run.
 */
final class PendingRun
{
    private ?string $model = null;

    private ?string $group = null;

    private ?int $limit = null;

    private ?float $maxCost = null;

    /** @var ?Closure(EvalCase): void */
    private ?Closure $onCaseStart = null;

    /** @var ?Closure(CaseResult): void */
    private ?Closure $onCaseEnd = null;

    public function __construct(
        private readonly EvalRunner $runner,
        public readonly AgentEval $eval,
    ) {}

    /**
     * The model that answers. Without it, or with null, the eval selects the model (AgentEval::model()).
     */
    public function usingModel(?string $model): self
    {
        $this->model = $model;

        return $this;
    }

    /**
     * Only the cases of one group of the dataset. Without it, or with null, the run has each group.
     */
    public function group(?string $group): self
    {
        $this->group = $group;

        return $this;
    }

    /**
     * The most cases of the run, from the start of the dataset or of the group. Without it, or with null, the run
     * has each case.
     */
    public function limit(?int $limit): self
    {
        $this->limit = $limit;

        return $this;
    }

    /**
     * The most the run may cost, in USD. The runner stops before the next request when the cost of the run
     * reaches it. Without it, or with null, the run has no cost limit.
     */
    public function maxCost(?float $usd): self
    {
        $this->maxCost = $usd;

        return $this;
    }

    /**
     * Calls the closure before the request of each case.
     *
     * @param  Closure(EvalCase): void  $callback
     */
    public function onCaseStart(Closure $callback): self
    {
        $this->onCaseStart = $callback;

        return $this;
    }

    /**
     * Calls the closure with the result of each case, when the case ends. A command writes the line of the
     * case here, so the output grows during the run.
     *
     * @param  Closure(CaseResult): void  $callback
     */
    public function onCaseEnd(Closure $callback): self
    {
        $this->onCaseEnd = $callback;

        return $this;
    }

    public function run(): RunResult
    {
        return $this->runner->run($this);
    }

    public function model(): ?string
    {
        return $this->model;
    }

    /**
     * True when the run has a cost limit and this cost reached it.
     */
    public function reachedMaxCost(float $costUsd): bool
    {
        return $this->maxCost !== null && $costUsd >= $this->maxCost;
    }

    /**
     * The cases of the run: the cases of the dataset or of the group, to the limit.
     *
     * @return Collection<int, EvalCase>
     */
    public function cases(): Collection
    {
        $dataset = $this->eval->dataset();
        $cases = $this->group === null ? $dataset->cases : $dataset->inGroup($this->group);

        return $this->limit === null ? $cases : $cases->take($this->limit)->values();
    }

    public function caseStarts(EvalCase $case): void
    {
        if ($this->onCaseStart !== null) {
            ($this->onCaseStart)($case);
        }
    }

    public function caseEnds(CaseResult $result): void
    {
        if ($this->onCaseEnd !== null) {
            ($this->onCaseEnd)($result);
        }
    }
}
