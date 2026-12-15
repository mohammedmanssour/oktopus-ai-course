<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\DraftSupportRequestAnswer;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Prompts\SupportRequestPrompt;
use Modules\Support\Tests\Support\MakesAnswers;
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
    public function it_asks_for_the_model_of_the_draft_answers_in_the_configuration(): void
    {
        config(['support.drafts.model' => 'claude-haiku-5-5']);
        $supportRequest = SupportRequest::factory()->create();
        $mock = AnswerQuestion::partialMock();
        $mock->shouldReceive('usingModel')->once()->with('claude-haiku-5-5')->andReturnSelf();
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
