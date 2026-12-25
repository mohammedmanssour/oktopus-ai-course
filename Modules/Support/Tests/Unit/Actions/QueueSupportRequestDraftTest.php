<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Jobs\BroadcastAgent;
use Laravel\Ai\QueuedAgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Actions\QueueSupportRequestDraft;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Agents\SupportInstructions;
use Modules\Support\Enums\DraftFailureReason;
use Modules\Support\Enums\DraftStatus;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Prompts\SupportRequestPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class QueueSupportRequestDraftTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase;

    #[Test]
    public function it_stores_a_pending_draft_with_the_invocation_id_of_the_run(): void
    {
        Queue::fake();
        SupportAgent::fake();
        $admin = User::factory()->create();
        $supportRequest = SupportRequest::factory()->create();

        $draft = QueueSupportRequestDraft::make()->handle($admin, $supportRequest);

        $this->assertSame(1, SupportRequestDraft::query()->count());
        $this->assertSame([
            'support_request_id' => $supportRequest->id,
            'admin_id' => $admin->id,
            'status' => DraftStatus::Pending,
            'failure_reason' => null,
            'text' => null,
            'is_complete' => null,
            'model' => null,
            'input_tokens' => null,
            'output_tokens' => null,
            'instructions_version' => SupportInstructions::for(Channel::UserApp, SupportTask::Draft)->version(),
        ], $draft->fresh()?->only([
            'support_request_id', 'admin_id', 'status', 'failure_reason', 'text', 'is_complete', 'model', 'input_tokens', 'output_tokens', 'instructions_version',
        ]));
        Queue::assertPushed(BroadcastAgent::class, fn (BroadcastAgent $job): bool => $job->invocationId === $draft->refresh()->invocation_id);
    }

    #[Test]
    public function the_queued_prompt_has_the_help_articles_of_the_channel_of_the_writer(): void
    {
        Queue::fake();
        SupportAgent::fake();
        $supportRequest = SupportRequest::factory()->create(['body' => 'How do I pay my last trip?']);
        $this->withRetrievalFor($supportRequest->body);

        QueueSupportRequestDraft::make()->handle(User::factory()->create(), $supportRequest);

        SupportAgent::assertQueued(fn (QueuedAgentPrompt $prompt): bool => str_contains($prompt->prompt, '<help_article slug="pay-an-unpaid-trip" title="Settle an unpaid trip">'));
    }

    #[Test]
    public function the_run_goes_to_the_ai_queue_with_one_try_and_the_model_of_the_draft_answers(): void
    {
        Queue::fake();
        SupportAgent::fake();
        config(['support.drafts.model' => 'claude-sonnet-5-5']);
        $supportRequest = SupportRequest::factory()->create();

        QueueSupportRequestDraft::make()->handle(User::factory()->create(), $supportRequest);

        SupportAgent::assertQueued(fn (QueuedAgentPrompt $prompt): bool => $prompt->prompt === SupportRequestPrompt::for($supportRequest)
            && $prompt->model === 'claude-sonnet-5-5');
        Queue::assertPushedOn(AiQueue::Queue, BroadcastAgent::class, fn (BroadcastAgent $job): bool => $job->connection === AiQueue::Connection
            && $job->tries === 1);
        Queue::assertCount(1);
    }

    #[Test]
    public function the_events_of_the_run_go_to_the_private_channel_of_the_admin_who_asked_and_to_no_other_channel(): void
    {
        Queue::fake();
        SupportAgent::fake();
        $admin = User::factory()->create();

        QueueSupportRequestDraft::make()->handle($admin, SupportRequest::factory()->create());

        Queue::assertPushed(BroadcastAgent::class, fn (BroadcastAgent $job): bool => $job->channels instanceof PrivateChannel
            && $job->channels->name === "private-admins.{$admin->id}");
    }

    #[Test]
    public function the_agent_runs_for_the_writer_of_the_support_request_and_uses_no_token_budget(): void
    {
        config(['support.tools.deferred_loading' => false]);
        Queue::fake();
        SupportAgent::fake();
        $supportRequest = SupportRequest::factory()->create();

        QueueSupportRequestDraft::make()->handle(User::factory()->create(), $supportRequest);

        Queue::assertPushed(BroadcastAgent::class, function (BroadcastAgent $job): bool {
            $this->assertInstanceOf(SupportAgent::class, $job->agent);
            $this->assertInstanceOf(HasTools::class, $job->agent);
            $this->assertSame(['LookupTrip', 'ListTrips', 'LookupPayments', 'FindHelpArticles', 'LookupRefunds', 'ListSupportRequests'], array_map(class_basename(...), [...$job->agent->tools()]));
            $this->assertNull($job->agent->tokenUser());

            return true;
        });
    }

    #[Test]
    public function for_a_support_request_from_the_driver_app_the_agent_has_the_draft_set_of_a_driver_after_the_job_is_serialized(): void
    {
        config(['support.tools.deferred_loading' => false]);
        Queue::fake();
        SupportAgent::fake();
        $supportRequest = SupportRequest::factory()->create(['channel' => Channel::DriverApp]);

        QueueSupportRequestDraft::make()->handle(User::factory()->create(), $supportRequest);

        Queue::assertPushed(BroadcastAgent::class, function (BroadcastAgent $job): bool {
            $agent = unserialize(serialize($job))->agent;
            $this->assertInstanceOf(SupportAgent::class, $agent);
            $this->assertSame(['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus', 'FindHelpArticles', 'ListSupportRequests'], array_map(class_basename(...), [...$agent->tools()]));

            return true;
        });
    }

    #[Test]
    public function the_worker_runs_the_agent_with_the_tools_of_the_writer_and_completes_the_draft(): void
    {
        $writer = User::factory()->create();
        $trip = Trip::factory()->for($writer, 'rider')->paid()->create();
        $supportRequest = SupportRequest::factory()->for($writer)->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), $this->textResponse(self::AnswerText, 9986, 496)]);

        $draft = QueueSupportRequestDraft::make()->handle(User::factory()->create(), $supportRequest)->fresh();

        $this->assertSame(DraftStatus::Completed, $draft?->status);
        $this->assertSame(self::AnswerText, $draft->text);
        $this->assertTrue($draft->is_complete);
        $this->assertSame('claude-sonnet-5-5', $draft->model);
        $this->assertSame(9986, $draft->input_tokens);
        $this->assertSame(496, $draft->output_tokens);
        $this->assertNotNull($draft->invocation_id);
        $this->assertSame(0, QuestionTokenUsage::query()->count());
    }

    #[Test]
    public function a_run_that_fails_in_the_worker_marks_the_draft_failed_with_the_reason(): void
    {
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));
        $supportRequest = SupportRequest::factory()->create();

        try {
            // The fast tests run the job in the call (the `sync` driver), so the error of the job comes back here.
            // On Redis, the call returns the pending draft, and the worker gets the error.
            QueueSupportRequestDraft::make()->handle(User::factory()->create(), $supportRequest);
            $this->fail('The sync driver did not give the error of the job.');
        } catch (ProviderConnectionException) {
            $draft = SupportRequestDraft::query()->sole();
            $this->assertSame(DraftStatus::Failed, $draft->status);
            $this->assertSame(DraftFailureReason::ProviderError, $draft->failure_reason);
            $this->assertNull($draft->text);
        }
    }

    #[Test]
    public function a_queue_that_refuses_the_job_marks_the_draft_failed_and_gives_the_error(): void
    {
        SupportAgent::fake();
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Connection refused'));

        try {
            QueueSupportRequestDraft::make()->handle(User::factory()->create(), SupportRequest::factory()->create());
            $this->fail('The action did not throw.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Connection refused', $exception->getMessage());
            $draft = SupportRequestDraft::query()->sole();
            $this->assertSame(DraftStatus::Failed, $draft->status);
            $this->assertSame(DraftFailureReason::NotQueued, $draft->failure_reason);
        }
    }
}
