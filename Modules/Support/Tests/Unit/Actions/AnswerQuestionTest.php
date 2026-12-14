<?php

namespace Modules\Support\Tests\Unit\Actions;

use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Tests\Support\MakesAnswers;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswerQuestionTest extends TestCase
{
    use MakesAnswers;

    #[Test]
    public function it_returns_the_text_of_the_model(): void
    {
        SupportAgent::fake([self::AnswerText]);

        $answer = AnswerQuestion::make()->handle('Why is my fare higher?');

        $this->assertSame(self::AnswerText, $answer->text);
    }

    #[Test]
    public function it_keeps_the_model_and_the_tokens_that_the_ai_provider_counted(): void
    {
        SupportAgent::fake([$this->textResponse(inputTokens: 2664, outputTokens: 590)]);

        $answer = AnswerQuestion::make()->handle('Why is my fare higher?');

        $this->assertSame('claude-sonnet-5-5', $answer->meta->model);
        $this->assertSame(2664, $answer->meta->input_tokens);
        $this->assertSame(590, $answer->meta->output_tokens);
        $this->assertTrue($answer->meta->is_complete);
    }

    #[Test]
    public function it_sends_one_prompt_with_the_question_and_the_instructions_of_the_file(): void
    {
        SupportAgent::fake([self::AnswerText]);

        AnswerQuestion::make()->handle('Why is my fare higher?');

        SupportAgent::assertPromptedTimes(1);
        SupportAgent::assertPrompted('Why is my fare higher?');
        SupportAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $this->assertSame(
                trim((string) file_get_contents(module_path('Support', SupportAgent::InstructionsPath))),
                $prompt->agent->instructions(),
            );

            return true;
        });
    }

    #[Test]
    public function without_a_model_the_call_uses_the_default_model_of_the_provider(): void
    {
        SupportAgent::fake([self::AnswerText]);

        AnswerQuestion::make()->handle('Why is my fare higher?');

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === config('ai.providers.anthropic.models.text.default'));
    }

    #[Test]
    public function a_model_changes_the_model_of_this_call(): void
    {
        SupportAgent::fake([self::AnswerText]);

        AnswerQuestion::make()->usingModel('claude-haiku-5-5')->handle('Why is my fare higher?');

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5');
    }

    #[Test]
    public function a_connection_error_of_the_ai_provider_becomes_a_timeout_of_the_app(): void
    {
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        try {
            AnswerQuestion::make()->handle('Why is my fare higher?');
            $this->fail('The action did not throw.');
        } catch (AiProviderTimeoutException $exception) {
            $this->assertInstanceOf(ProviderConnectionException::class, $exception->getPrevious());
        }
    }

    #[Test]
    public function another_error_of_the_ai_provider_makes_the_assistant_unavailable(): void
    {
        SupportAgent::fake(fn () => throw RateLimitedException::forProvider('anthropic'));

        try {
            AnswerQuestion::make()->handle('Why is my fare higher?');
            $this->fail('The action did not throw.');
        } catch (AiProviderUnavailableException $exception) {
            $this->assertInstanceOf(RateLimitedException::class, $exception->getPrevious());
        }
    }
}
