<?php

namespace Modules\Support\Tests\Support;

use Modules\Support\Data\TriageData;

/**
 * Builds the triage of a model for a test, so no test calls the AI provider.
 */
trait MakesTriages
{
    /**
     * The array that the model wrote for a support request about a fare. Each test changes the keys it is about.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    protected function triageAnswer(array $answer = []): array
    {
        return [
            'category' => 'fare',
            'priority' => 'normal',
            'language' => 'en',
            'summary' => 'Rider asks why the final fare of 100.90 AED is higher than the estimate of 90.40 AED.',
            'is_safety_report' => false,
            'amounts' => [
                ['value' => 9040, 'currency' => 'AED', 'label' => 'estimate'],
                ['value' => 10090, 'currency' => null, 'label' => 'final_fare'],
            ],
            ...$answer,
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    protected function triage(array $answer = [], int $inputTokens = 2335, int $outputTokens = 146): TriageData
    {
        return TriageData::fromArray([
            ...$this->triageAnswer($answer),
            'meta' => [
                'model' => 'claude-sonnet-5-5',
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'is_complete' => true,
            ],
        ]);
    }
}
