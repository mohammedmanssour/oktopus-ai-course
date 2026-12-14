<?php

namespace Modules\Support\Tests\Unit\Actions;

use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Support\Actions\WriteTriage;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Enums\AmountLabel;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Exceptions\TriageNotValidException;
use Modules\Support\Prompts\UserText;
use Modules\Support\Tests\Support\MakesTriages;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WriteTriageTest extends TestCase
{
    use MakesTriages;

    #[Test]
    public function it_returns_the_triage_of_the_model_as_typed_data(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer(['category' => 'payment', 'priority' => 'high'])]);

        $triage = WriteTriage::make()->handle($this->farePrompt());

        $this->assertSame(SupportRequestCategory::Payment, $triage->category);
        $this->assertSame(SupportRequestPriority::High, $triage->priority);
        $this->assertSame('en', $triage->language);
        $this->assertFalse($triage->is_safety_report);
        $this->assertCount(2, $triage->amounts);
        $this->assertSame(9040, $triage->amounts[0]->value);
        $this->assertSame(AmountLabel::Estimate, $triage->amounts[0]->label);
    }

    #[Test]
    public function a_plain_array_in_the_fake_gives_the_model_of_the_call_and_zero_tokens(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        $triage = WriteTriage::make()->handle($this->farePrompt(), 'claude-haiku-5-5');

        $this->assertSame('claude-haiku-5-5', $triage->meta->model);
        $this->assertSame(0, $triage->meta->input_tokens);
        $this->assertSame(0, $triage->meta->output_tokens);
    }

    #[Test]
    public function it_keeps_the_model_and_the_tokens_that_the_ai_provider_counted(): void
    {
        SupportRequestTriageAgent::fake([$this->fakeTriageResponse(inputTokens: 2369, outputTokens: 146)]);

        $triage = WriteTriage::make()->handle($this->farePrompt());

        $this->assertSame('claude-sonnet-5-5', $triage->meta->model);
        $this->assertSame(2369, $triage->meta->input_tokens);
        $this->assertSame(146, $triage->meta->output_tokens);
        $this->assertTrue($triage->meta->is_complete);
    }

    #[Test]
    public function it_sends_one_prompt_with_the_text_of_the_writer_between_the_tags_and_the_instructions_of_the_file(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        WriteTriage::make()->handle($this->farePrompt());

        SupportRequestTriageAgent::assertPromptedTimes(1);
        SupportRequestTriageAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $this->assertStringStartsWith('Task: write the triage of the support request below.', $prompt->prompt);
            $this->assertStringEndsWith(UserText::OpeningTag."\n".self::FareText."\n".UserText::ClosingTag, $prompt->prompt);
            $this->assertSame(
                trim((string) file_get_contents(module_path('Support', SupportRequestTriageAgent::InstructionsPath))),
                $prompt->agent->instructions(),
            );

            return true;
        });
    }

    #[Test]
    public function without_a_model_the_call_uses_the_default_model_of_the_provider(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        WriteTriage::make()->handle($this->farePrompt());

        SupportRequestTriageAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === config('ai.providers.anthropic.models.text.default'));
    }

    #[Test]
    public function a_model_changes_the_model_of_this_call(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        WriteTriage::make()->handle($this->farePrompt(), 'claude-haiku-5-5');

        SupportRequestTriageAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5');
    }

    #[Test]
    public function an_answer_outside_the_rules_of_the_schema_is_not_valid_and_names_the_field(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer(['summary' => str_repeat('a', SupportRequestTriageAgent::MaxSummaryLength + 1)])]);

        try {
            WriteTriage::make()->handle($this->farePrompt());
            $this->fail('The action did not throw.');
        } catch (TriageNotValidException $exception) {
            $this->assertSame(TriageFailureReason::NotValid, $exception->reason);
            $this->assertSame(['summary'], $exception->fields);
        }
    }

    #[Test]
    public function a_connection_error_of_the_ai_provider_becomes_a_timeout_of_the_app(): void
    {
        SupportRequestTriageAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        try {
            WriteTriage::make()->handle($this->farePrompt());
            $this->fail('The action did not throw.');
        } catch (AiProviderTimeoutException $exception) {
            $this->assertInstanceOf(ProviderConnectionException::class, $exception->getPrevious());
        }
    }

    #[Test]
    public function another_error_of_the_ai_provider_makes_the_assistant_unavailable(): void
    {
        SupportRequestTriageAgent::fake(fn () => throw ProviderOverloadedException::forProvider('anthropic'));

        try {
            WriteTriage::make()->handle($this->farePrompt());
            $this->fail('The action did not throw.');
        } catch (AiProviderUnavailableException $exception) {
            $this->assertInstanceOf(ProviderOverloadedException::class, $exception->getPrevious());
        }
    }
}
