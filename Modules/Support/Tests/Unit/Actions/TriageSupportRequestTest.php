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
        $supportRequest = SupportRequest::factory()->create();
        WriteTriage::mock()->shouldReceive('handle')
            ->once()
            ->with(TriagePrompt::for($supportRequest), null)
            ->andReturn($this->triage());

        $triage = TriageSupportRequest::make()->handle($supportRequest)->fresh();

        $this->assertSame(1, SupportRequestTriage::query()->count());
        $this->assertSame([
            'support_request_id' => $supportRequest->id,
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
            'support_request_id', 'category', 'priority', 'language', 'summary', 'is_safety_report', 'amounts',
            'model', 'input_tokens', 'output_tokens', 'instructions_version',
        ]));
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[Test]
    #[DataProvider('safetyReportsWithAWrongPriority')]
    public function a_safety_report_is_urgent_whatever_priority_the_model_gave(array $answer): void
    {
        WriteTriage::mock()->shouldReceive('handle')->andReturn($this->triage($answer));

        $triage = TriageSupportRequest::make()->handle(SupportRequest::factory()->create());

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

        $triage = TriageSupportRequest::make()->handle(SupportRequest::factory()->create());

        $this->assertSame(SupportRequestPriority::High, $triage->priority);
        $this->assertFalse($triage->is_safety_report);
    }

    #[Test]
    public function it_asks_for_the_model_of_the_triage_in_the_configuration(): void
    {
        config(['support.triage.model' => 'claude-haiku-5-5']);
        $supportRequest = SupportRequest::factory()->create();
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
        $supportRequest = SupportRequest::factory()->create();
        WriteTriage::mock()->shouldReceive('handle')
            ->once()
            ->with(TriagePrompt::for($supportRequest), 'claude-sonnet-5-5')
            ->andReturn($this->triage());

        TriageSupportRequest::make()->handle($supportRequest, 'claude-sonnet-5-5');
    }

    #[Test]
    public function a_second_triage_of_the_same_support_request_adds_a_row(): void
    {
        $supportRequest = SupportRequest::factory()->create();
        WriteTriage::mock()->shouldReceive('handle')->twice()->andReturn(
            $this->triage(['priority' => 'normal']),
            $this->triage(['priority' => 'high']),
        );

        TriageSupportRequest::make()->handle($supportRequest);
        $second = TriageSupportRequest::make()->handle($supportRequest);

        $this->assertSame(2, $supportRequest->hasMany(SupportRequestTriage::class)->count());
        $this->assertTrue($supportRequest->latestTriage?->is($second));
    }

    #[Test]
    public function it_logs_the_usage_and_the_two_priorities_and_not_the_text_of_the_writer_or_the_summary(): void
    {
        $supportRequest = SupportRequest::factory()->create();
        WriteTriage::mock()->shouldReceive('handle')->andReturn(
            $this->triage(['category' => 'safety', 'is_safety_report' => true, 'priority' => 'normal']),
        );
        Log::shouldReceive('info')->once()->withArgs(function (string $message, array $context) use ($supportRequest): bool {
            $this->assertSame('The model wrote a triage.', $message);
            $this->assertSame([
                'support_request_id' => $supportRequest->id,
                'triage_id' => SupportRequestTriage::query()->sole()->id,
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
            TriageSupportRequest::make()->handle(SupportRequest::factory()->create());
            $this->fail('The action did not throw.');
        } catch (AiProviderUnavailableException) {
            $this->assertSame(0, SupportRequestTriage::query()->count());
        }
    }
}
