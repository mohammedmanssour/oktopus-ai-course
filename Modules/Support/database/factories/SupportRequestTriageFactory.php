<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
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
}
