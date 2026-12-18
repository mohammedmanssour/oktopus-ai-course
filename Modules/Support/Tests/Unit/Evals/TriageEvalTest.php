<?php

namespace Modules\Support\Tests\Unit\Evals;

use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Ai\Enums\CaseStatus;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRunner;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Evals\TriageEval;
use Modules\Support\Prompts\UserText;
use Modules\Support\Tests\Support\MakesTriages;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TriageEvalTest extends TestCase
{
    use MakesTriages;

    #[Test]
    public function a_case_with_each_field_correct_passes_with_the_tokens_of_the_answer(): void
    {
        SupportRequestTriageAgent::fake([$this->fakeTriageResponse(inputTokens: 2369, outputTokens: 146)]);

        $result = $this->runCase($this->fareCase());

        $this->assertTrue($result->passed());
        $this->assertSame(['category', 'priority', 'language', 'is_safety_report', 'amounts'], $result->scores->pluck('name')->all());
        $this->assertSame(2369, $result->output->inputTokens);
        $this->assertSame(146, $result->output->outputTokens);
        $this->assertSame(1, $result->output->steps);
        $this->assertSame(36, strlen((string) $result->output->invocationId));
    }

    #[Test]
    public function the_output_keeps_the_answer_of_the_model_with_each_scored_field_and_the_summary(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer(['priority' => 'high'])]);

        $result = $this->runCase($this->fareCase());

        $this->assertSame([
            'category' => 'fare',
            'priority' => 'high',
            'language' => 'en',
            'is_safety_report' => false,
            'amounts' => [9040, 10090],
            'summary' => 'Rider asks why the final fare of 100.90 AED is higher than the estimate of 90.40 AED.',
        ], $result->output->value);
    }

    #[Test]
    public function a_wrong_value_fails_the_case_and_the_score_has_the_expected_value_and_the_output(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer(['priority' => 'high'])]);

        $result = $this->runCase($this->fareCase());

        $this->assertFalse($result->passed());
        $this->assertCount(1, $result->failedScores());
        $this->assertSame('priority', $result->failedScores()[0]->name);
        $this->assertSame('normal', $result->failedScores()[0]->expected);
        $this->assertSame('high', $result->failedScores()[0]->output);
    }

    #[Test]
    public function a_field_without_an_expected_value_is_not_scored(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer(['language' => 'ar', 'amounts' => []])]);

        $result = $this->runCase($this->fareCase(['language' => null, 'amounts' => null]));

        $this->assertTrue($result->passed());
        $this->assertSame(['category', 'priority', 'is_safety_report'], $result->scores->pluck('name')->all());
        $this->assertNull($result->score('language'));
    }

    #[Test]
    public function the_amounts_compare_as_values_in_any_order(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer(['amounts' => [
            ['value' => 10090, 'currency' => null, 'label' => 'final_fare'],
            ['value' => 9040, 'currency' => 'AED', 'label' => 'estimate'],
        ]])]);

        $result = $this->runCase($this->fareCase());

        $score = $result->score('amounts');
        $this->assertNotNull($score);
        $this->assertTrue($score->passed);
        $this->assertSame([10090, 9040], $score->output);
    }

    #[Test]
    public function an_answer_that_is_not_valid_is_a_failed_case_with_the_reason_and_its_tokens(): void
    {
        SupportRequestTriageAgent::fake([$this->fakeTriageResponse(['summary' => str_repeat('a', SupportRequestTriageAgent::MaxSummaryLength + 1)], 2369, 300)]);

        $result = $this->runCase($this->fareCase());

        $this->assertSame(CaseStatus::NotValid, $result->status());
        $this->assertTrue($result->hasAnswer());
        $this->assertFalse($result->passed());
        $this->assertSame('not_valid (summary)', $result->output->failureReason);
        $this->assertNull($result->output->value);
        $this->assertTrue($result->scores->isEmpty());
        $this->assertSame(2369, $result->output->inputTokens);
        $this->assertSame(300, $result->output->outputTokens);
        $this->assertSame(1, $result->output->steps);
        $this->assertNotNull($result->output->invocationId);
    }

    #[Test]
    public function an_error_of_the_ai_provider_is_an_error_case_that_is_not_scored(): void
    {
        SupportRequestTriageAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        $result = $this->runCase($this->fareCase());

        $this->assertSame(CaseStatus::Error, $result->status());
        $this->assertFalse($result->hasAnswer());
        $this->assertFalse($result->passed());
        $this->assertSame('The assistant did not answer in time. Try again.', $result->output->error);
        $this->assertSame(0, $result->output->inputTokens);
    }

    #[Test]
    public function it_sends_the_prompt_of_the_support_request_of_the_case_with_its_channel(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        $this->runCase($this->fareCase(channel: 'driver-app'));

        SupportRequestTriageAgent::assertPromptedTimes(1);
        SupportRequestTriageAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $this->assertStringContainsString('The writer sent it from the driver app, as a driver.', $prompt->prompt);
            $this->assertStringEndsWith(UserText::OpeningTag."\n".self::FareText."\n".UserText::ClosingTag, $prompt->prompt);

            return true;
        });
    }

    #[Test]
    public function without_a_model_it_uses_the_model_of_the_triage_in_the_configuration(): void
    {
        config(['support.triage.model' => 'claude-haiku-5-5']);
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        $this->runCase($this->fareCase());

        SupportRequestTriageAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5');
    }

    #[Test]
    public function a_model_changes_the_model_of_the_run(): void
    {
        config(['support.triage.model' => null]);
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        $this->runCase($this->fareCase(), 'claude-opus-5-5');

        SupportRequestTriageAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-opus-5-5');
    }

    #[Test]
    public function the_model_of_a_run_is_the_option_then_the_configuration_then_the_default_of_the_ai_provider(): void
    {
        config(['support.triage.model' => 'claude-haiku-5-5', 'ai.providers.anthropic.models.text.default' => 'claude-sonnet-5-5']);

        $this->assertSame('claude-opus-5-5', (new TriageEval)->model('claude-opus-5-5'));
        $this->assertSame('claude-haiku-5-5', (new TriageEval)->model(null));

        config(['support.triage.model' => null]);

        $this->assertSame('claude-sonnet-5-5', (new TriageEval)->model(null));
    }

    #[Test]
    public function the_instructions_version_is_the_version_of_the_triage_agent(): void
    {
        $this->assertSame((new SupportRequestTriageAgent)->instructionsVersion(), (new TriageEval)->instructionsVersion());
        $this->assertSame(8, strlen((new TriageEval)->instructionsVersion()));
    }

    /**
     * One case through the runner: the task of the eval, then its scorers.
     */
    private function runCase(EvalCase $case, ?string $model = null): CaseResult
    {
        return $this->app->make(EvalRunner::class)->runCase(new TriageEval, $case, (new TriageEval)->model($model));
    }

    /**
     * The case of the support request of FareText, with each field expected. A null in $expected removes
     * the field, so the case does not score it.
     *
     * @param  array<string, mixed>  $expected
     */
    private function fareCase(array $expected = [], string $channel = 'user-app'): EvalCase
    {
        return new EvalCase('fare-estimate', 'demo', ['channel' => $channel, 'text' => self::FareText], array_filter([
            'category' => 'fare',
            'priority' => 'normal',
            'language' => 'en',
            'is_safety_report' => false,
            'amounts' => [9040, 10090],
            ...$expected,
        ], fn (mixed $value): bool => $value !== null));
    }
}
