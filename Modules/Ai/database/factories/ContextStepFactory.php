<?php

namespace Modules\Ai\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Ai\Models\ContextStep;

/**
 * @extends Factory<ContextStep>
 */
class ContextStepFactory extends Factory
{
    protected $model = ContextStep::class;

    /**
     * The first step of a question about all trips: the model calls ListTrips.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invocation_id' => '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10',
            'conversation_id' => null,
            'turn' => null,
            'step' => 1,
            'agent' => 'Modules\Support\Agents\SupportAgent',
            'user_id' => null,
            'channel' => null,
            'task' => null,
            'model' => 'claude-sonnet-5-5',
            'is_final_step' => false,
            'limited' => false,
            'removed_characters' => 0,
            'summary_through_turn' => null,
            'finish_reason' => 'tool_calls',
            'error' => null,
            'input_tokens' => 4576,
            'output_tokens' => 254,
            'cache_read_tokens' => 0,
            'cache_write_tokens' => 0,
            'duration_ms' => 3100,
            'tools_offered' => ['LookupTrip', 'ListTrips', 'LookupPayments'],
            'tool_calls' => ['ListTrips'],
            'sizes' => [
                'instructions' => 9400,
                'tool_definitions' => 2100,
                'output_schema' => 0,
                'user_messages' => 300,
                'assistant_messages' => 0,
                'tool_results' => [],
                'history_messages' => 0,
                'history_tool_results' => 0,
            ],
        ];
    }

    /**
     * A step that failed: the AI provider did not answer.
     */
    public function failed(string $exception = 'Laravel\Ai\Exceptions\ProviderConnectionException'): static
    {
        return $this->state([
            'finish_reason' => null,
            'error' => $exception,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cache_read_tokens' => null,
            'cache_write_tokens' => null,
            'tool_calls' => [],
        ]);
    }
}
