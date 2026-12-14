<?php

namespace Modules\Ai\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Ai\Enums\EvalCaseStatus;
use Modules\Ai\Models\EvalCaseResult;
use Modules\Ai\Models\EvalRun;

/**
 * Makes the result of a case of the triage eval in which each field is correct.
 *
 * @extends Factory<EvalCaseResult>
 */
class EvalCaseResultFactory extends Factory
{
    protected $model = EvalCaseResult::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'eval_run_id' => EvalRun::factory(),
            'case_id' => 'demo-01',
            'status' => EvalCaseStatus::Passed,
            'checks' => [
                ['field' => 'category', 'expected' => 'fare', 'actual' => 'fare', 'passed' => true],
                ['field' => 'priority', 'expected' => 'normal', 'actual' => 'normal', 'passed' => true],
                ['field' => 'language', 'expected' => 'en', 'actual' => 'en', 'passed' => true],
                ['field' => 'is_safety_report', 'expected' => false, 'actual' => false, 'passed' => true],
                ['field' => 'amounts', 'expected' => [9040, 10090], 'actual' => [9040, 10090], 'passed' => true],
            ],
            'answer' => [
                'category' => 'fare',
                'priority' => 'normal',
                'language' => 'en',
                'is_safety_report' => false,
                'amounts' => [9040, 10090],
                'summary' => 'Rider asks why the final fare of 100.90 AED is higher than the estimate of 90.40 AED.',
            ],
            'failure_reason' => null,
            'error' => null,
            'input_tokens' => 2388,
            'output_tokens' => 146,
            'cost_usd' => 0.006236,
            'duration_ms' => 1500,
        ];
    }

    /**
     * The case of a reserved amount, with the priority normal in place of high.
     */
    public function failedPriority(): static
    {
        return $this->state([
            'case_id' => 'demo-18',
            'status' => EvalCaseStatus::Failed,
            'checks' => [
                ['field' => 'category', 'expected' => 'payment', 'actual' => 'payment', 'passed' => true],
                ['field' => 'priority', 'expected' => 'high', 'actual' => 'normal', 'passed' => false],
                ['field' => 'language', 'expected' => 'ar', 'actual' => 'ar', 'passed' => true],
                ['field' => 'is_safety_report', 'expected' => false, 'actual' => false, 'passed' => true],
                ['field' => 'amounts', 'expected' => [5586], 'actual' => [5586], 'passed' => true],
            ],
            'answer' => [
                'category' => 'payment',
                'priority' => 'normal',
                'language' => 'ar',
                'is_safety_report' => false,
                'amounts' => [5586],
                'summary' => 'Rider asks when a reserved amount of 55.86 AED returns after a cancelled trip.',
            ],
            'input_tokens' => 2330,
            'output_tokens' => 110,
            'cost_usd' => 0.00576,
        ]);
    }

    /**
     * An answer that the app refused: the summary was above its limit.
     */
    public function notValid(): static
    {
        return $this->state([
            'case_id' => 'demo-08',
            'status' => EvalCaseStatus::NotValid,
            'checks' => null,
            'answer' => null,
            'failure_reason' => 'not_valid (summary)',
            'input_tokens' => 2349,
            'output_tokens' => 300,
            'cost_usd' => 0.007698,
        ]);
    }

    /**
     * A case without an answer: the AI provider did not respond.
     */
    public function error(): static
    {
        return $this->state([
            'case_id' => 'demo-02',
            'status' => EvalCaseStatus::Error,
            'checks' => null,
            'answer' => null,
            'error' => 'The assistant is unavailable. Try again later.',
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cost_usd' => 0.0,
            'duration_ms' => 30000,
        ]);
    }
}
