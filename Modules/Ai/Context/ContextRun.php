<?php

namespace Modules\Ai\Context;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Modules\Ai\Models\ContextStep;

/**
 * The rows of the context inspector for one run, with the sums that the reports print: the tokens, the time, and
 * the estimated tokens of each part of the context in each step and in the run.
 *
 * The estimate of a part is its share of the real input tokens of each step, in proportion to its characters
 * (ContextSizes::estimatedTokens()). A part that each step sends again counts in each step: that is the cost.
 */
final readonly class ContextRun
{
    /**
     * @param  list<ContextStep>  $steps  the rows of one run, in the sequence of the steps
     */
    private function __construct(public array $steps) {}

    /**
     * @param  Collection<int, ContextStep>|list<ContextStep>  $steps  the rows of one run
     */
    public static function of(Collection|array $steps): self
    {
        $steps = array_values(collect($steps)->sortBy([['step', 'asc'], ['id', 'asc']])->all());

        if ($steps === []) {
            throw new InvalidArgumentException('A run has one step or more.');
        }

        return new self($steps);
    }

    public function first(): ContextStep
    {
        return $this->steps[0];
    }

    public function inputTokens(): int
    {
        return array_sum(array_map(fn (ContextStep $step): int => $step->input_tokens, $this->steps));
    }

    public function outputTokens(): int
    {
        return array_sum(array_map(fn (ContextStep $step): int => $step->output_tokens, $this->steps));
    }

    public function durationMs(): int
    {
        return array_sum(array_map(fn (ContextStep $step): int => $step->duration_ms, $this->steps));
    }

    /**
     * The steps that ended with an exception.
     */
    public function failedSteps(): int
    {
        return count(array_filter($this->steps, fn (ContextStep $step): bool => $step->error !== null));
    }

    /**
     * The estimated input tokens of each part in each step, by the name of the part and then by the number of the
     * step. A part that is zero in each step is not in the list.
     *
     * @return array<string, array<int, int>>
     */
    public function estimatedTokensByStep(): array
    {
        return $this->byStep(fn (ContextStep $step): array => $step->estimatedTokens());
    }

    /**
     * The characters of each part in each step, in the same form as estimatedTokensByStep().
     *
     * @return array<string, array<int, int>>
     */
    public function charactersByStep(): array
    {
        return $this->byStep(fn (ContextStep $step): array => $step->contextSizes()->parts());
    }

    /**
     * The estimated input tokens of each part in the whole run, the largest first.
     *
     * @return array<string, int>
     */
    public function estimatedTokensByPart(): array
    {
        $totals = array_map(array_sum(...), $this->estimatedTokensByStep());

        arsort($totals);

        return $totals;
    }

    /**
     * The part with the most estimated input tokens in the run, and its share of the input tokens. Null for a run
     * without input tokens: each step failed.
     *
     * @return array{part: string, tokens: int, share: float}|null
     */
    public function largestPart(): ?array
    {
        $input = $this->inputTokens();
        $parts = $this->estimatedTokensByPart();

        if ($input === 0 || $parts === []) {
            return null;
        }

        $part = (string) array_key_first($parts);

        return ['part' => $part, 'tokens' => $parts[$part], 'share' => $parts[$part] / $input];
    }

    /**
     * @param  callable(ContextStep): array<string, int>  $values
     * @return array<string, array<int, int>>
     */
    private function byStep(callable $values): array
    {
        $parts = [];

        foreach ($this->steps as $step) {
            foreach ($values($step) as $part => $value) {
                $parts[$part][$step->step] = $value;
            }
        }

        $parts = array_filter($parts, fn (array $steps): bool => array_sum($steps) > 0);

        foreach ($parts as $part => $steps) {
            foreach ($this->steps as $step) {
                $parts[$part][$step->step] ??= 0;
            }

            ksort($parts[$part]);
        }

        return $parts;
    }
}
