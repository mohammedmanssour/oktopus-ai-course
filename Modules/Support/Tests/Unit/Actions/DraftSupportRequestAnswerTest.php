<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\DraftSupportRequestAnswer;
use Modules\Support\Actions\SearchHelpArticleChunksByKeyword;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Agents\SupportInstructions;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Prompts\SupportRequestPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Support\Tools\LookupDrivenTrip;
use Modules\Support\Tools\LookupTrip;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DraftSupportRequestAnswerTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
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
        $mock->shouldReceive('onChannel')->once()->with(Channel::UserApp)->andReturnSelf();
        $mock->shouldReceive('forTask')->once()->with(SupportTask::Draft)->andReturnSelf();
        $mock->shouldNotReceive('countingTokensFor');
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
            'instructions_version' => SupportInstructions::for(Channel::UserApp, SupportTask::Draft)->version(),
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
    public function the_prompt_has_the_help_articles_of_the_channel_of_the_writer_and_no_admin_policy(): void
    {
        $supportRequest = SupportRequest::factory()->create(['channel' => Channel::UserApp, 'body' => 'How do I pay my last trip?']);
        $this->withRetrievalFor($supportRequest->body);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->withChunk(FakeVectors::vector([1, 0]))->create(['slug' => 'unpaid-trip-policy']);
        SupportAgent::fake([$this->textResponse('Open the trip in the app.', 5400, 180)]);

        DraftSupportRequestAnswer::make()->handle(User::factory()->create(), $supportRequest);

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '<help_article slug="pay-an-unpaid-trip" title="Settle an unpaid trip">')
            && ! str_contains($prompt->prompt, 'unpaid-trip-policy'));
    }

    #[Test]
    public function a_failed_search_does_not_fail_the_draft(): void
    {
        $supportRequest = SupportRequest::factory()->create(['body' => 'How do I pay my last trip?']);
        $this->withRetrievalFor($supportRequest->body);
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Rate limit exceeded.')));
        SearchHelpArticleChunksByKeyword::mock()->shouldReceive('handle')->andReturn(collect());
        SupportAgent::fake([$this->textResponse('Open the trip in the app.', 5400, 180)]);

        $draft = DraftSupportRequestAnswer::make()->handle(User::factory()->create(), $supportRequest);

        $this->assertSame('Open the trip in the app.', $draft->text);
        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'The search of the help articles failed for this question.'));
    }

    #[Test]
    public function for_a_support_request_from_the_user_app_the_agent_runs_for_the_writer_with_the_draft_set_of_a_rider(): void
    {
        config(['support.tools.deferred_loading' => false]);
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
            $this->assertSame(['LookupTrip', 'ListTrips', 'LookupPayments', 'FindHelpArticles', 'LookupRefunds', 'ListSupportRequests'], array_map(class_basename(...), $tools));
            $this->assertInstanceOf(LookupTrip::class, $tools[0]);
            $this->assertStringStartsWith("Trip {$trip->id}. Status: ", $tools[0]->handle(new Request(['trip_id' => $trip->id])));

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
    public function for_a_support_request_from_the_driver_app_the_agent_runs_for_the_writer_with_the_draft_set_of_a_driver(): void
    {
        config(['support.tools.deferred_loading' => false]);
        $writer = User::factory()->create();
        $driven = Trip::factory()->paid()->create(['driver_id' => $writer->id]);
        $supportRequest = SupportRequest::factory()->fromDriverApp()->for($writer)->create(['trip_id' => $driven->id]);
        SupportAgent::fake([self::AnswerText]);

        $draft = DraftSupportRequestAnswer::make()->handle(User::factory()->create(), $supportRequest);

        $this->assertSame(SupportInstructions::for(Channel::DriverApp, SupportTask::Draft)->version(), $draft->instructions_version);
        SupportAgent::assertPrompted(function (AgentPrompt $prompt) use ($driven): bool {
            $this->assertSame(SupportInstructions::for(Channel::DriverApp, SupportTask::Draft)->text, $prompt->agent->instructions());
            $this->assertStringContainsString("The writer attached trip {$driven->id} to it. Read it with the LookupDrivenTrip tool", $prompt->prompt);
            $tools = $prompt->agent instanceof HasTools ? [...$prompt->agent->tools()] : [];
            $this->assertSame(['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus', 'FindHelpArticles', 'ListSupportRequests'], array_map(class_basename(...), $tools));
            $this->assertInstanceOf(LookupDrivenTrip::class, $tools[0]);
            $this->assertStringStartsWith("Trip {$driven->id}. Status: ", $tools[0]->handle(new Request(['trip_id' => $driven->id])));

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
        $mock->shouldReceive('onChannel')->once()->with(Channel::UserApp)->andReturnSelf();
        $mock->shouldReceive('forTask')->once()->with(SupportTask::Draft)->andReturnSelf();
        $mock->shouldNotReceive('countingTokensFor');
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
        $mock->shouldReceive('onChannel')->once()->with(Channel::UserApp)->andReturnSelf();
        $mock->shouldReceive('forTask')->once()->with(SupportTask::Draft)->andReturnSelf();
        $mock->shouldNotReceive('countingTokensFor');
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
            'instructions_version' => SupportInstructions::for(Channel::UserApp, SupportTask::Draft)->version(),
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2664,
            'output_tokens' => 590,
            'cache_read_tokens' => null,
            'cache_write_tokens' => null,
            'is_complete' => true,
            'steps' => 1,
            'tool_calls' => 0,
            'reached_step_limit' => false,
            'reached_context_limit' => false,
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
