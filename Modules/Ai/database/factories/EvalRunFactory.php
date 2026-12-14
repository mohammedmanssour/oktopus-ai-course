<?php

namespace Modules\Ai\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Ai\Enums\EvalRunStatus;
use Modules\Ai\Models\EvalRun;

/**
 * Makes a completed run of the triage eval in which each case passed.
 *
 * @extends Factory<EvalRun>
 */
class EvalRunFactory extends Factory
{
    protected $model = EvalRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'eval' => 'triage',
            'note' => null,
            'status' => EvalRunStatus::Completed,
            'model' => 'claude-sonnet-5-5',
            'instructions_version' => '125e7044',
            'dataset_version' => 'c4d1e8f0',
            'cases' => 38,
            'answered' => 38,
            'passed' => 38,
            'not_valid' => 0,
            'errors' => 0,
            'scores' => [
                'category' => ['correct' => 38, 'scored' => 38],
                'priority' => ['correct' => 38, 'scored' => 38],
                'language' => ['correct' => 36, 'scored' => 36],
                'is_safety_report' => ['correct' => 38, 'scored' => 38],
                'amounts' => ['correct' => 35, 'scored' => 35],
            ],
            'input_tokens' => 90012,
            'output_tokens' => 5201,
            'cost_usd' => 0.232034,
            'duration_ms' => 55800,
        ];
    }

    /**
     * A run in which two cases had a wrong priority.
     */
    public function withTwoFailedPriorities(): static
    {
        return $this->state([
            'instructions_version' => '32825585',
            'passed' => 36,
            'scores' => [
                'category' => ['correct' => 38, 'scored' => 38],
                'priority' => ['correct' => 36, 'scored' => 38],
                'language' => ['correct' => 36, 'scored' => 36],
                'is_safety_report' => ['correct' => 38, 'scored' => 38],
                'amounts' => ['correct' => 35, 'scored' => 35],
            ],
            'input_tokens' => 87998,
            'output_tokens' => 5121,
            'cost_usd' => 0.227206,
            'duration_ms' => 61900,
        ]);
    }
}
