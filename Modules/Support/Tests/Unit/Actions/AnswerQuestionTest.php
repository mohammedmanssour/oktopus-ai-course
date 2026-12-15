<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tools\LookupTrip;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswerQuestionTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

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
        $this->assertSame(1, $answer->meta->steps);
        $this->assertSame(0, $answer->meta->tool_calls);
        $this->assertSame([], $answer->tool_calls);
    }

    #[Test]
    public function without_a_user_the_agent_has_no_tools(): void
    {
        SupportAgent::fake([self::AnswerText]);

        AnswerQuestion::make()->handle('Why is my fare higher?');

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->agent instanceof HasTools && [...$prompt->agent->tools()] === []);
    }

    #[Test]
    public function with_a_user_the_agent_has_the_tool_that_reads_a_trip_of_that_user(): void
    {
        $user = User::factory()->create();
        SupportAgent::fake([self::AnswerText]);

        AnswerQuestion::make()->actingFor($user)->handle('Why is my fare higher?');

        SupportAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $tools = $prompt->agent instanceof HasTools ? [...$prompt->agent->tools()] : [];

            $this->assertCount(1, $tools);
            $this->assertInstanceOf(LookupTrip::class, $tools[0]);

            return true;
        });
    }

    #[Test]
    public function when_the_model_asks_for_the_tool_the_answer_has_the_tool_call_and_two_steps(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([
            new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]),
            $this->textResponse('The final fare is '.$trip->final_fare?->toDecimal().' AED.', 5400, 180),
        ]);

        $answer = AnswerQuestion::make()->actingFor($user)->handle('Why is my fare higher?');

        $this->assertSame('The final fare is '.$trip->final_fare?->toDecimal().' AED.', $answer->text);
        $this->assertCount(1, $answer->tool_calls);
        $this->assertSame('LookupTrip', $answer->tool_calls[0]->name);
        $this->assertSame(['trip_id' => $trip->id], $answer->tool_calls[0]->arguments);
        $this->assertSame(2, $answer->meta->steps);
        $this->assertSame(1, $answer->meta->tool_calls);
        $this->assertSame(5400, $answer->meta->input_tokens);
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
