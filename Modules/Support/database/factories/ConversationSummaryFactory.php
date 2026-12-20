<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Support\Models\ConversationSummary;

/**
 * Makes the summary of the first four turns of a conversation about the trips of a rider.
 *
 * @extends Factory<ConversationSummary>
 */
class ConversationSummaryFactory extends Factory
{
    protected $model = ConversationSummary::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'conversation_id' => (string) Str::uuid7(),
            'through_turn' => 4,
            'summary' => [
                'facts' => [
                    'Turn 1: the rider paid 1992.91 AED in total for 37 completed trips.',
                    'Turn 2: trip 150 on 18 October had a final fare of 112.60 AED.',
                ],
                'wishes' => [],
                'open_questions' => [],
                'text' => 'The rider asks about the fares of the trips.',
            ],
            'model' => 'claude-haiku-5-5',
            'instructions_version' => 'abcd1234',
            'input_tokens' => 3000,
            'output_tokens' => 300,
        ];
    }
}
