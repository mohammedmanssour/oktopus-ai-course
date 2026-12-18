<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\DraftSupportRequestAnswer;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Prompts\SupportRequestPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tools\LookupTrip;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DraftSupportRequestAnswerTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    #[Test]
    public function it_stores_the_draft_answer_with_its_admin_its_usage_and_the_version_of_the_instructions(): void
    {
        config(['support.drafts.model' => null]);
        $admin = User::factory()->create();
        $supportRequest = SupportRequest::factory()->create();
        $mock = AnswerQuestion::partialMock();
        $mock->shouldReceive('usingModel')->once()->with(null)->andReturnSelf();
        $mock->shouldReceive('actingFor')->once()->with($supportRequest->user)->andReturnSelf();
        $mock->shouldReceive('handle')->once()->with(SupportRequestPrompt::for($supportRequest))->andReturn($this->answer(2664, 590));

        $draft = DraftSupportRequestAnswer::make()->handle($admin, $supportRequest);

        $this->assertSame(1, SupportRequestDraft::query()->count());
        $this->assertSame([
            'support_request_id' => $supportRequest->id,
            'admin_id' => $admin->id,
            'text' => 'The final fare uses the real time of the trip.',
            'is_complete' => true,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2664,
            'output_tokens' => 590,
            'instructions_version' => (new SupportAgent)->instructionsVersion(),
        ], $draft->fresh()?->only([
            'support_request_id', 'admin_id', 'text', 'is_complete', 'model', 'input_tokens', 'output_tokens', 'instructions_version',
        ]));
    }

    #[Test]
    public function the_complete_path_stores_what_the_agent_answered(): void
    {
        SupportAgent::fake([$this->textResponse(inputTokens: 2664, outputTokens: 590)]);
        $admin = User::factory()->create();
        $supportRequest = SupportRequest::factory()->create();

        $draft = DraftSupportRequestAnswer::make()->handle($admin, $supportRequest)->fresh();

        SupportAgent::assertPrompted(SupportRequestPrompt::for($supportRequest));
        $this->assertSame([
            'text' => self::AnswerText,
            'is_complete' => true,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2664,
            'output_tokens' => 590,
        ], $draft?->only(['text', 'is_complete', 'model', 'input_tokens', 'output_tokens']));
    }

    #[Test]
    public function for_a_support_request_from_the_user_app_the_agent_runs_for_the_writer_with_the_tools_of_the_writer(): void
    {
        $writer = User::factory()->create();
        $trip = Trip::factory()->for($writer, 'rider')->paid()->create();
        $supportRequest = SupportRequest::factory()->for($writer)->create(['trip_id' => $trip->id]);
        SupportAgent::fake([
            new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]),
            $this->textResponse('The final fare is '.$trip->final_fare?->toDecimal().' AED.', 5400, 180),
        ]);

        $draft = DraftSupportRequestAnswer::make()->handle(User::factory()->create(), $supportRequest);

        SupportAgent::assertPrompted(function (AgentPrompt $prompt) use ($trip): bool {
            $this->assertStringContainsString("The writer attached trip {$trip->id} to it. Read it with the LookupTrip tool", $prompt->prompt);
            $tools = $prompt->agent instanceof HasTools ? [...$prompt->agent->tools()] : [];
            $this->assertSame(['LookupTrip', 'ListTrips', 'LookupPayments'], array_map(class_basename(...), $tools));
            $this->assertInstanceOf(LookupTrip::class, $tools[0]);
            $this->assertSame($trip->id, json_decode($tools[0]->handle(new Request(['trip_id' => $trip->id])), true)['data']['id']);

            return true;
        });
        $this->assertSame('The final fare is '.$trip->final_fare?->toDecimal().' AED.', $draft->text);
        $this->assertSame(5400, $draft->input_tokens);
    }

    #[Test]
    public function the_tools_of_the_draft_flow_read_the_trips_of_the_writer_and_not_the_trips_of_the_admin(): void
    {
        $admin = User::factory()->create();
        $adminsTrip = Trip::factory()->for($admin, 'rider')->paid()->create();
        $supportRequest = SupportRequest::factory()->create(['trip_id' => null]);
        SupportAgent::fake([
            new ToolCall('call-1', 'LookupTrip', ['trip_id' => $adminsTrip->id]),
            self::AnswerText,
        ]);

        DraftSupportRequestAnswer::make()->handle($admin, $supportRequest);

        SupportAgent::assertPrompted(function (AgentPrompt $prompt) use ($adminsTrip): bool {
            $tools = $prompt->agent instanceof HasTools ? [...$prompt->agent->tools()] : [];
            $this->assertInstanceOf(LookupTrip::class, $tools[0]);
            $this->assertSame("No trip with the id {$adminsTrip->id} belongs to this user.", $tools[0]->handle(new Request(['trip_id' => $adminsTrip->id])));

            return true;
        });
    }

    #[Test]
    public function a_draft_answer_uses_no_token_budget_of_the_writer_or_of_the_admin(): void
    {
        SupportAgent::fake([$this->textResponse(inputTokens: 2664, outputTokens: 590)]);
        $supportRequest = SupportRequest::factory()->create();

        DraftSupportRequestAnswer::make()->handle(User::factory()->create(), $supportRequest);

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->agent instanceof SupportAgent && $prompt->agent->tokenUser() === null);
        $this->assertSame(0, QuestionTokenUsage::query()->count());
    }

    #[Test]
    public function for_a_support_request_from_the_driver_app_the_agent_has_no_tools(): void
    {
        $supportRequest = SupportRequest::factory()->fromDriverApp()->create(['trip_id' => Trip::factory()->paid()->create()->id]);
        SupportAgent::fake([self::AnswerText]);

        DraftSupportRequestAnswer::make()->handle(User::factory()->create(), $supportRequest);

        SupportAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $this->assertStringContainsString('You cannot see that trip.', $prompt->prompt);
            $this->assertSame([], $prompt->agent instanceof HasTools ? [...$prompt->agent->tools()] : null);

            return true;
        });
    }

    #[Test]
    public function it_asks_for_the_model_of_the_draft_answers_in_the_configuration(): void
    {
        config(['support.drafts.model' => 'claude-haiku-5-5']);
        $supportRequest = SupportRequest::factory()->create();
        $mock = AnswerQuestion::partialMock();
        $mock->shouldReceive('usingModel')->once()->with('claude-haiku-5-5')->andReturnSelf();
        $mock->shouldReceive('actingFor')->once()->with($supportRequest->user)->andReturnSelf();
        $mock->shouldReceive('handle')->once()->with(SupportRequestPrompt::for($supportRequest))->andReturn($this->answer());

        DraftSupportRequestAnswer::make()->handle(User::factory()->create(), $supportRequest);
    }

    #[Test]
    public function a_model_that_the_caller_names_wins_over_the_configuration(): void
    {
        config(['support.drafts.model' => 'claude-haiku-5-5']);
        $supportRequest = SupportRequest::factory()->create();
        $mock = AnswerQuestion::partialMock();
        $mock->shouldReceive('usingModel')->once()->with('claude-sonnet-5-5')->andReturnSelf();
        $mock->shouldReceive('actingFor')->once()->with($supportRequest->user)->andReturnSelf();
        $mock->shouldReceive('handle')->once()->with(SupportRequestPrompt::for($supportRequest))->andReturn($this->answer());

        DraftSupportRequestAnswer::make()->handle(User::factory()->create(), $supportRequest, 'claude-sonnet-5-5');
    }

    #[Test]
    public function a_draft_answer_that_stopped_at_the_output_limit_is_stored_as_not_complete(): void
    {
        AnswerQuestion::partialMock()->shouldReceive('handle')->andReturn($this->answer(2664, 2000, isComplete: false));

        $draft = DraftSupportRequestAnswer::make()->handle(User::factory()->create(), SupportRequest::factory()->create());

        $this->assertFalse($draft->is_complete);
    }

    #[Test]
    public function it_logs_the_usage_and_not_the_text_of_the_support_request_or_of_the_draft_answer(): void
    {
        $admin = User::factory()->create();
        $supportRequest = SupportRequest::factory()->create();
        AnswerQuestion::partialMock()->shouldReceive('handle')->andReturn($this->answer(2664, 590));
        Log::shouldReceive('info')->once()->with('The model wrote a draft answer.', [
            'admin_id' => $admin->id,
            'support_request_id' => $supportRequest->id,
            'instructions_version' => (new SupportAgent)->instructionsVersion(),
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2664,
            'output_tokens' => 590,
            'is_complete' => true,
            'steps' => 1,
            'tool_calls' => 0,
            'reached_step_limit' => false,
            'invocation_id' => null,
        ]);

        DraftSupportRequestAnswer::make()->handle($admin, $supportRequest);
    }

    #[Test]
    public function a_call_that_fails_stores_no_draft_answer(): void
    {
        AnswerQuestion::partialMock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Overloaded.')));

        try {
            DraftSupportRequestAnswer::make()->handle(User::factory()->create(), SupportRequest::factory()->create());
            $this->fail('The action did not throw.');
        } catch (AiProviderUnavailableException) {
            $this->assertSame(0, SupportRequestDraft::query()->count());
        }
    }
}
