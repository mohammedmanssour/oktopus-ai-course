<?php

namespace Modules\Support\Tests\Unit\Actions;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Actions\WriteTriage;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use Modules\Support\Prompts\TriagePrompt;
use Modules\Support\Tests\Support\MakesTriages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TriageSupportRequestTest extends TestCase
{
    use MakesTriages,
        RefreshDatabase;

    #[Test]
    public function it_stores_the_triage_with_its_usage_and_the_version_of_the_instructions(): void
    {
        config(['support.triage.model' => null]);
        $supportRequest = $this->fareSupportRequest();
        WriteTriage::mock()->shouldReceive('handle')
            ->once()
            ->with(TriagePrompt::for($supportRequest), null)
            ->andReturn($this->triage());

        $triage = TriageSupportRequest::make()->handle($supportRequest)->fresh();

        $this->assertSame(1, SupportRequestTriage::query()->count());
        $this->assertSame([
            'support_request_id' => $supportRequest->id,
            'status' => TriageStatus::Completed,
            'failure_reason' => null,
            'attempts' => 1,
            'category' => SupportRequestCategory::Fare,
            'priority' => SupportRequestPriority::Normal,
            'language' => 'en',
            'summary' => 'Rider asks why the final fare of 100.90 AED is higher than the estimate of 90.40 AED.',
            'is_safety_report' => false,
            'amounts' => [
                ['value' => 9040, 'currency' => 'AED', 'label' => 'estimate'],
                ['value' => 10090, 'currency' => null, 'label' => 'final_fare'],
            ],
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2335,
            'output_tokens' => 146,
            'instructions_version' => (new SupportRequestTriageAgent)->instructionsVersion(),
        ], $triage?->only([
            'support_request_id', 'status', 'failure_reason', 'attempts', 'category', 'priority', 'language', 'summary', 'is_safety_report', 'amounts',
            'model', 'input_tokens', 'output_tokens', 'instructions_version',
        ]));
    }

    #[Test]
    public function the_complete_path_stores_what_the_agent_answered_after_the_checks_of_the_boundary(): void
    {
        SupportRequestTriageAgent::fake([$this->fakeTriageResponse(['category' => 'payment', 'priority' => 'high'], 2369, 146)]);
        $supportRequest = $this->fareSupportRequest();

        $triage = TriageSupportRequest::make()->handle($supportRequest)->fresh();

        SupportRequestTriageAgent::assertPrompted(TriagePrompt::for($supportRequest));
        $this->assertSame([
            'status' => TriageStatus::Completed,
            'attempts' => 1,
            'category' => SupportRequestCategory::Payment,
            'priority' => SupportRequestPriority::High,
            'amounts' => [
                ['value' => 9040, 'currency' => 'AED', 'label' => 'estimate'],
                ['value' => 10090, 'currency' => null, 'label' => 'final_fare'],
            ],
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2369,
            'output_tokens' => 146,
        ], $triage?->only(['status', 'attempts', 'category', 'priority', 'amounts', 'model', 'input_tokens', 'output_tokens']));
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[Test]
    #[DataProvider('safetyReportsWithAWrongPriority')]
    public function a_safety_report_is_urgent_whatever_priority_the_model_gave(array $answer): void
    {
        WriteTriage::mock()->shouldReceive('handle')->andReturn($this->triage($answer));

        $triage = TriageSupportRequest::make()->handle($this->fareSupportRequest());

        $this->assertSame(SupportRequestPriority::Urgent, $triage->priority);
        $this->assertTrue($triage->is_safety_report);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function safetyReportsWithAWrongPriority(): array
    {
        return [
            'the flag, with a normal priority' => [['category' => 'safety', 'is_safety_report' => true, 'priority' => 'normal']],
            'the flag in a refund, with a low priority' => [['category' => 'refund', 'is_safety_report' => true, 'priority' => 'low']],
            'the category without the flag' => [['category' => 'safety', 'is_safety_report' => false, 'priority' => 'high']],
        ];
    }

    #[Test]
    public function a_support_request_that_is_no_safety_report_keeps_the_priority_of_the_model(): void
    {
        WriteTriage::mock()->shouldReceive('handle')->andReturn($this->triage(['category' => 'payment', 'priority' => 'high']));

        $triage = TriageSupportRequest::make()->handle($this->fareSupportRequest());

        $this->assertSame(SupportRequestPriority::High, $triage->priority);
        $this->assertFalse($triage->is_safety_report);
    }

    #[Test]
    public function it_asks_for_the_model_of_the_triage_in_the_configuration(): void
    {
        config(['support.triage.model' => 'claude-haiku-5-5']);
        $supportRequest = $this->fareSupportRequest();
        WriteTriage::mock()->shouldReceive('handle')
            ->once()
            ->with(TriagePrompt::for($supportRequest), 'claude-haiku-5-5')
            ->andReturn($this->triage());

        TriageSupportRequest::make()->handle($supportRequest);
    }

    #[Test]
    public function a_model_that_the_caller_names_wins_over_the_configuration(): void
    {
        config(['support.triage.model' => 'claude-haiku-5-5']);
        $supportRequest = $this->fareSupportRequest();
        WriteTriage::mock()->shouldReceive('handle')
            ->once()
            ->with(TriagePrompt::for($supportRequest), 'claude-sonnet-5-5')
            ->andReturn($this->triage());

        TriageSupportRequest::make()->handle($supportRequest, 'claude-sonnet-5-5');
    }

    #[Test]
    public function a_second_triage_of_the_same_support_request_adds_a_row(): void
    {
        $supportRequest = $this->fareSupportRequest();
        WriteTriage::mock()->shouldReceive('handle')->twice()->andReturn(
            $this->triage(['priority' => 'normal']),
            $this->triage(['priority' => 'high']),
        );

        TriageSupportRequest::make()->handle($supportRequest);
        $second = TriageSupportRequest::make()->handle($supportRequest);

        $this->assertSame(2, $supportRequest->triages()->count());
        $this->assertTrue($supportRequest->latestTriage?->is($second));
    }

    #[Test]
    public function it_logs_the_usage_and_the_two_priorities_and_not_the_text_of_the_writer_or_the_summary(): void
    {
        $supportRequest = $this->fareSupportRequest();
        WriteTriage::mock()->shouldReceive('handle')->andReturn(
            $this->triage(['category' => 'safety', 'is_safety_report' => true, 'priority' => 'normal']),
        );
        Log::shouldReceive('info')->once()->withArgs(function (string $message, array $context) use ($supportRequest): bool {
            $this->assertSame('The model wrote a triage.', $message);
            $this->assertSame([
                'support_request_id' => $supportRequest->id,
                'triage_id' => SupportRequestTriage::query()->sole()->id,
                'attempts' => 1,
                'category' => 'safety',
                'priority' => 'urgent',
                'priority_of_the_model' => 'normal',
                'is_safety_report' => true,
                'instructions_version' => (new SupportRequestTriageAgent)->instructionsVersion(),
                'model' => 'claude-sonnet-5-5',
                'input_tokens' => 2335,
                'output_tokens' => 146,
            ], $context);

            return true;
        });

        TriageSupportRequest::make()->handle($supportRequest);
    }

    #[Test]
    public function a_call_that_fails_stores_no_triage(): void
    {
        WriteTriage::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Overloaded.')));

        try {
            TriageSupportRequest::make()->handle($this->fareSupportRequest());
            $this->fail('The action did not throw.');
        } catch (AiProviderUnavailableException) {
            $this->assertSame(0, SupportRequestTriage::query()->count());
        }
    }

    #[Test]
    public function an_answer_that_is_not_valid_gets_one_retry_and_the_triage_counts_the_tokens_of_the_two(): void
    {
        config(['support.triage.model' => null]);
        $supportRequest = $this->fareSupportRequest();
        WriteTriage::mock()->shouldReceive('handle')
            ->twice()
            ->with(TriagePrompt::for($supportRequest), null)
            ->andReturnUsing(
                fn () => throw $this->notValid(TriageFailureReason::Cut, [], outputTokens: 1500),
                fn () => $this->triage(),
            );

        $triage = TriageSupportRequest::make()->handle($supportRequest);

        $this->assertSame(TriageStatus::Completed, $triage->status);
        $this->assertSame(2, $triage->attempts);
        $this->assertSame(SupportRequestCategory::Fare, $triage->category);
        $this->assertSame(2335 + 2335, $triage->input_tokens);
        $this->assertSame(1500 + 146, $triage->output_tokens);
        $this->assertSame(1, SupportRequestTriage::query()->count());
    }

    #[Test]
    public function after_two_answers_that_are_not_valid_it_stores_a_failed_triage_with_the_last_reason(): void
    {
        $supportRequest = $this->fareSupportRequest();
        WriteTriage::mock()->shouldReceive('handle')
            ->twice()
            ->andReturnUsing(
                fn () => throw $this->notValid(TriageFailureReason::Refused, [], outputTokens: 12),
                fn () => throw $this->notValid(TriageFailureReason::NotValid, ['language', 'summary'], outputTokens: 170),
            );

        $triage = TriageSupportRequest::make()->handle($supportRequest)->fresh();

        $this->assertSame([
            'support_request_id' => $supportRequest->id,
            'status' => TriageStatus::Failed,
            'failure_reason' => TriageFailureReason::NotValid,
            'failed_fields' => ['language', 'summary'],
            'attempts' => 2,
            'category' => null,
            'priority' => null,
            'language' => null,
            'summary' => null,
            'is_safety_report' => null,
            'amounts' => null,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 4670,
            'output_tokens' => 182,
            'instructions_version' => (new SupportRequestTriageAgent)->instructionsVersion(),
        ], $triage?->only([
            'support_request_id', 'status', 'failure_reason', 'failed_fields', 'attempts', 'category', 'priority',
            'language', 'summary', 'is_safety_report', 'amounts', 'model', 'input_tokens', 'output_tokens',
            'instructions_version',
        ]));
        $this->assertTrue($supportRequest->latestTriage?->is($triage));
    }

    #[Test]
    public function an_invented_amount_is_not_valid_and_gets_the_retry(): void
    {
        $supportRequest = SupportRequest::factory()->create(['body' => 'The app said 90.40 AED when I booked. Why is the final fare higher?']);
        WriteTriage::mock()->shouldReceive('handle')->twice()->andReturn(
            $this->triage(),
            $this->triage(['amounts' => [['value' => 9040, 'currency' => 'AED', 'label' => 'estimate']]]),
        );

        $triage = TriageSupportRequest::make()->handle($supportRequest);

        $this->assertSame(TriageStatus::Completed, $triage->status);
        $this->assertSame(2, $triage->attempts);
        $this->assertSame([['value' => 9040, 'currency' => 'AED', 'label' => 'estimate']], $triage->amounts);
    }

    #[Test]
    public function it_makes_no_third_request(): void
    {
        WriteTriage::mock()->shouldReceive('handle')->times(TriageSupportRequest::MaxAttempts)->andThrow($this->notValid());

        $this->assertSame(TriageStatus::Failed, TriageSupportRequest::make()->handle($this->fareSupportRequest())->status);
        $this->assertSame(2, TriageSupportRequest::MaxAttempts);
    }

    #[Test]
    public function it_logs_each_answer_that_is_not_valid_and_the_failure_with_the_field_names_and_no_text(): void
    {
        $supportRequest = $this->fareSupportRequest();
        WriteTriage::mock()->shouldReceive('handle')->twice()->andThrow($this->notValid(TriageFailureReason::NotValid, ['summary']));
        $version = (new SupportRequestTriageAgent)->instructionsVersion();
        $warnings = [];
        Log::shouldReceive('warning')->twice()->withArgs(function (string $message, array $context) use (&$warnings): bool {
            $warnings[] = [$message, $context];

            return true;
        });
        Log::shouldReceive('error')->once()->withArgs(function (string $message, array $context) use ($supportRequest, $version): bool {
            $this->assertSame('The triage failed. An admin must read the support request.', $message);
            $this->assertSame([
                'support_request_id' => $supportRequest->id,
                'triage_id' => SupportRequestTriage::query()->sole()->id,
                'attempts' => 2,
                'reason' => 'not_valid',
                'fields' => ['summary'],
                'instructions_version' => $version,
                'model' => 'claude-sonnet-5-5',
                'input_tokens' => 4670,
                'output_tokens' => 292,
            ], $context);

            return true;
        });

        TriageSupportRequest::make()->handle($supportRequest);

        $this->assertSame([
            ['The model wrote a triage that is not valid.', [
                'support_request_id' => $supportRequest->id,
                'attempt' => 1,
                'reason' => 'not_valid',
                'fields' => ['summary'],
                'instructions_version' => $version,
                'model' => 'claude-sonnet-5-5',
                'input_tokens' => 2335,
                'output_tokens' => 146,
            ]],
            ['The model wrote a triage that is not valid.', [
                'support_request_id' => $supportRequest->id,
                'attempt' => 2,
                'reason' => 'not_valid',
                'fields' => ['summary'],
                'instructions_version' => $version,
                'model' => 'claude-sonnet-5-5',
                'input_tokens' => 2335,
                'output_tokens' => 146,
            ]],
        ], $warnings);
    }

    #[Test]
    public function an_error_of_the_ai_provider_on_the_retry_stores_no_triage(): void
    {
        WriteTriage::mock()->shouldReceive('handle')->twice()->andReturnUsing(
            fn () => throw $this->notValid(),
            fn () => throw new AiProviderUnavailableException(new Exception('Overloaded.')),
        );

        $this->expectException(AiProviderUnavailableException::class);

        try {
            TriageSupportRequest::make()->handle($this->fareSupportRequest());
        } finally {
            $this->assertSame(0, SupportRequestTriage::query()->count());
        }
    }
}
