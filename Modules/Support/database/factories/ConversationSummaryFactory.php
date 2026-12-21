<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;

/**
 * Makes the summary of the first four turns of a stored conversation about the trips of a rider.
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
            'conversation_id' => StoredConversation::factory(),
            'through_turn' => 4,
            'summary' => [
                'notes' => [
                    ['turn' => 1, 'source' => 'tool', 'text' => 'The rider paid 1992.91 AED in total for 37 completed trips.', 'tool' => 'ListTrips', 'arguments' => []],
                    ['turn' => 2, 'source' => 'tool', 'text' => 'Trip 150 on 18 October had a final fare of 112.60 AED.', 'tool' => 'LookupTrip', 'arguments' => ['trip_id' => 150]],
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
