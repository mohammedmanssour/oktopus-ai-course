<?php

namespace Modules\Support\Tests\Unit\Data;

use Laravel\Ai\Responses\Data\FinishReason;
use Modules\Ai\Context\LimitedRuns;
use Modules\Support\Data\AnswerData;
use Modules\Support\Tests\Support\MakesAnswers;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswerDataTest extends TestCase
{
    use MakesAnswers;

    #[Test]
    public function a_complete_answer_keeps_its_text_its_model_and_its_usage(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse(inputTokens: 2664, outputTokens: 590));

        $this->assertSame(self::AnswerText, $answer->text);
        $this->assertSame('claude-sonnet-5-5', $answer->meta->model);
        $this->assertSame(2664, $answer->meta->input_tokens);
        $this->assertSame(590, $answer->meta->output_tokens);
        $this->assertTrue($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_of_a_run_that_the_context_limit_ended_is_not_complete(): void
    {
        $response = $this->agentResponse();
        app(LimitedRuns::class)->mark($response->invocationId, 0);

        $answer = AnswerData::fromAgentResponse($response, 5);

        $this->assertTrue($answer->meta->reached_context_limit);
        $this->assertFalse($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_of_a_run_below_the_context_limit_did_not_reach_it(): void
    {
        $this->assertFalse(AnswerData::fromAgentResponse($this->agentResponse(), 5)->meta->reached_context_limit);
    }

    #[Test]
    public function an_answer_that_reached_the_output_limit_is_not_complete_and_keeps_its_usage(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse('The final fare uses the', FinishReason::Length, 2664, 2000));

        $this->assertSame('The final fare uses the', $answer->text);
        $this->assertFalse($answer->meta->is_complete);
        $this->assertSame(2000, $answer->meta->output_tokens);
    }

    #[Test]
    public function an_answer_whose_last_step_ended_with_tool_calls_reached_the_step_limit_and_is_not_complete(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse('', FinishReason::ToolCalls, 14601, 120));

        $this->assertSame('', $answer->text);
        $this->assertTrue($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_that_used_each_step_of_the_limit_reached_it_and_is_not_complete(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponseWithToolCall('ListTrips', ['limit' => 20], '{"data":[]}'), maxSteps: 2);

        $this->assertSame(self::AnswerText, $answer->text);
        $this->assertTrue($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_below_the_step_limit_is_complete(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponseWithToolCall('ListTrips', ['limit' => 20], '{"data":[]}'), maxSteps: 3);

        $this->assertFalse($answer->meta->reached_step_limit);
        $this->assertTrue($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_with_a_tool_call_keeps_the_call_and_counts_the_steps_and_the_tokens_of_each_step(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponseWithToolCall('LookupTrip', ['trip_id' => 236], '{"data":{"id":236}}'));

        $this->assertSame(self::AnswerText, $answer->text);
        $this->assertCount(1, $answer->tool_calls);
        $this->assertSame('LookupTrip', $answer->tool_calls[0]->name);
        $this->assertSame(['trip_id' => 236], $answer->tool_calls[0]->arguments);
        $this->assertSame(2, $answer->meta->steps);
        $this->assertSame(1, $answer->meta->tool_calls);
        $this->assertSame(5700, $answer->meta->input_tokens);
        $this->assertSame(210, $answer->meta->output_tokens);
        $this->assertTrue($answer->meta->is_complete);
    }
}
