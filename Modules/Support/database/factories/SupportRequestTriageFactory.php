<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;

/**
 * Makes the triage of a support request about a fare, with a normal priority.
 *
 * @extends Factory<SupportRequestTriage>
 */
class SupportRequestTriageFactory extends Factory
{
    protected $model = SupportRequestTriage::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'support_request_id' => SupportRequest::factory(),
            'status' => TriageStatus::Completed,
            'failure_reason' => null,
            'failed_fields' => null,
            'attempts' => 1,
            'category' => SupportRequestCategory::Fare,
            'priority' => SupportRequestPriority::Normal,
            'language' => 'en',
            'summary' => 'Rider asks why the final fare of 100.90 AED is higher than the estimate of 90.40 AED.',
            'is_safety_report' => false,
            'amounts' => [
                ['value' => 9040, 'currency' => 'AED', 'label' => 'estimate'],
                ['value' => 10090, 'currency' => 'AED', 'label' => 'final_fare'],
            ],
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2335,
            'output_tokens' => 146,
            'instructions_version' => 'a1b2c3d4',
        ];
    }

    /**
     * A safety report, with the priority that the app gives to each one.
     */
    public function safetyReport(): static
    {
        return $this->state([
            'category' => SupportRequestCategory::Safety,
            'priority' => SupportRequestPriority::Urgent,
            'summary' => 'Rider reports that the driver used his phone and did not stop at a red light.',
            'is_safety_report' => true,
            'amounts' => [],
        ]);
    }

    /**
     * A triage that failed two times: the second answer had a summary above the limit.
     */
    public function failed(): static
    {
        return $this->state([
            'status' => TriageStatus::Failed,
            'failure_reason' => TriageFailureReason::NotValid,
            'failed_fields' => ['summary'],
            'attempts' => 2,
            'category' => null,
            'priority' => null,
            'language' => null,
            'summary' => null,
            'is_safety_report' => null,
            'amounts' => null,
            'input_tokens' => 4670,
            'output_tokens' => 292,
        ]);
    }
}
