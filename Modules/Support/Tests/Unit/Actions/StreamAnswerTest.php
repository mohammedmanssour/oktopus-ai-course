<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;
use Modules\Support\Actions\StreamAnswer;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StreamAnswerTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    #[Test]
    public function the_agent_streams_with_the_tools_of_the_user_and_records_no_usage(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), $this->textResponse(self::AnswerText, 5400, 180)]);

        $events = iterator_to_array(StreamAnswer::make()->actingFor($user)->handle('Why is my fare higher?'), false);

        $results = array_values(array_filter($events, fn (object $event): bool => $event instanceof ToolResult));
        $this->assertCount(1, $results);
        $this->assertSame($trip->id, json_decode((string) $results[0]->toolResult->result, true)['data']['id']);
        $this->assertSame(0, QuestionTokenUsage::query()->count());
        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->agent instanceof HasTools && count([...$prompt->agent->tools()]) === 3);
    }

    #[Test]
    public function a_model_changes_the_model_of_the_stream(): void
    {
        SupportAgent::fake([self::AnswerText]);

        iterator_to_array(StreamAnswer::make()->usingModel('claude-haiku-5-5')->handle('Why is my fare higher?'), false);

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5');
    }
}
