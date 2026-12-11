<?php

namespace Modules\Support\Tests\Support;

use Modules\Support\Data\AnswerData;

/**
 * Builds the answer of a model for a test, so no test calls the AI provider.
 */
trait MakesAnswers
{
    protected function answer(int $inputTokens = 65, int $outputTokens = 596, bool $isComplete = true): AnswerData
    {
        return AnswerData::fromArray([
            'text' => 'The final fare uses the real time of the trip.',
            'meta' => [
                'model' => 'claude-sonnet-5-5',
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'is_complete' => $isComplete,
            ],
        ]);
    }
}
