<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Agents\SupportInstructions;
use Modules\Support\Data\AnswerData;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tools\FindHelpArticles;
use Modules\Support\Tools\ListTrips;
use Modules\Support\Tools\LookupPayments;
use Modules\Support\Tools\LookupTrip;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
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
    public function with_a_user_the_agent_has_the_tools_that_read_the_trips_and_the_payments_of_that_user(): void
    {
        $user = User::factory()->create();
        SupportAgent::fake([self::AnswerText]);

        AnswerQuestion::make()->actingFor($user)->handle('Why is my fare higher?');

        SupportAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $tools = $prompt->agent instanceof HasTools ? [...$prompt->agent->tools()] : [];

            $this->assertCount(4, $tools);
            $this->assertInstanceOf(LookupTrip::class, $tools[0]);
            $this->assertInstanceOf(ListTrips::class, $tools[1]);
            $this->assertInstanceOf(LookupPayments::class, $tools[2]);
            $this->assertInstanceOf(FindHelpArticles::class, $tools[3]);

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
    public function a_wrong_argument_comes_back_to_the_model_as_a_tool_result_and_the_run_continues(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->cancelled()->create();
        SupportAgent::fake([
            new ToolCall('call-1', 'ListTrips', ['status' => 'canceled']),
            new ToolCall('call-2', 'ListTrips', ['status' => 'cancelled']),
            $this->textResponse('You have one cancelled trip.', 9100, 120),
        ]);

        $answer = AnswerQuestion::make()->actingFor($user)->handle('Show me my cancelled trips.');

        $this->assertSame('You have one cancelled trip.', $answer->text);
        $this->assertSame(3, $answer->meta->steps);
        $this->assertSame(2, $answer->meta->tool_calls);
        $this->assertSame(['status' => 'canceled'], $answer->tool_calls[0]->arguments);
        $this->assertSame(['status' => 'cancelled'], $answer->tool_calls[1]->arguments);
    }

    #[Test]
    public function the_sdk_gives_the_validation_message_to_the_model_as_a_result_that_did_not_fail(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->cancelled()->create();
        SupportAgent::fake([
            new ToolCall('call-1', 'ListTrips', ['status' => 'canceled', 'limit' => 50]),
            new ToolCall('call-2', 'ListTrips', ['status' => 'cancelled', 'limit' => 20]),
            self::AnswerText,
        ]);

        $response = (new SupportAgent($user))->prompt('Show me my cancelled trips.');

        $this->assertCount(2, $response->toolResults);
        $this->assertSame(
            'The status must be one of: requested, matched, en_route, in_progress, completed, cancelled. The limit field must be between 1 and 20.',
            $response->toolResults[0]->result,
        );
        $this->assertFalse($response->toolResults[0]->failed);
        $this->assertStringContainsString("\n{$trip->id} | ", (string) $response->toolResults[1]->result);
    }

    #[Test]
    public function a_run_that_uses_each_step_ends_with_the_text_of_the_last_step_and_is_not_complete(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->count(3)->create();
        SupportAgent::fake([
            new ToolCall('call-1', 'ListTrips', ['limit' => 1]),
            new ToolCall('call-2', 'ListTrips', ['limit' => 1, 'page' => 2]),
            new ToolCall('call-3', 'ListTrips', ['limit' => 1, 'page' => 3]),
            new ToolCall('call-4', 'ListTrips', ['limit' => 1, 'page' => 4]),
            $this->textResponse('You have three trips. I could not check older pages.', 20000, 150),
        ]);

        $answer = AnswerQuestion::make()->actingFor($user)->handle('How much did I pay in total?');

        $this->assertSame('You have three trips. I could not check older pages.', $answer->text);
        $this->assertSame(SupportAgent::MaxSteps, $answer->meta->steps);
        $this->assertSame(4, $answer->meta->tool_calls);
        $this->assertTrue($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
    }

    #[Test]
    public function a_tool_call_on_the_last_step_is_not_run_and_the_answer_is_not_complete(): void
    {
        $user = User::factory()->create();
        Trip::factory()->for($user, 'rider')->paid()->count(3)->create();
        SupportAgent::fake([
            new ToolCall('call-1', 'ListTrips', ['limit' => 1]),
            new ToolCall('call-2', 'ListTrips', ['limit' => 1, 'page' => 2]),
            new ToolCall('call-3', 'ListTrips', ['limit' => 1, 'page' => 3]),
            new ToolCall('call-4', 'ListTrips', ['limit' => 1, 'page' => 4]),
            new ToolCall('call-5', 'ListTrips', ['limit' => 1, 'page' => 5]),
        ]);

        $response = (new SupportAgent($user))->prompt('How much did I pay in total?');
        $answer = AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps);

        $this->assertCount(SupportAgent::MaxSteps, $response->steps);
        $this->assertSame('The agent reached its maximum number of steps without running this tool call.', $response->toolResults[4]->result);
        $this->assertTrue($response->toolResults[4]->failed);
        $this->assertSame('', $answer->text);
        $this->assertTrue($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
    }

    #[Test]
    public function a_tool_call_with_a_name_that_no_tool_has_gets_the_names_of_the_tools_and_the_run_continues(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user, 'rider')->paid()->create();
        SupportAgent::fake([
            new ToolCall('call-1', 'LookupTrips', ['trip_id' => $trip->id]),
            new ToolCall('call-2', 'LookupTrip', ['trip_id' => $trip->id]),
            self::AnswerText,
        ]);

        $response = (new SupportAgent($user))->prompt('Why is my fare higher?');

        $this->assertSame("Tool 'LookupTrips' does not exist. Available tools: LookupTrip, ListTrips, LookupPayments, FindHelpArticles.", $response->toolResults[0]->result);
        $this->assertTrue($response->toolResults[0]->failed);
        $this->assertStringStartsWith("Trip {$trip->id}. Status: ", (string) $response->toolResults[1]->result);
        $this->assertSame(self::AnswerText, $response->text);
        $this->assertCount(3, $response->steps);
    }

    #[Test]
    public function it_sends_one_prompt_with_the_question_and_the_instructions_of_a_direct_answer_in_the_user_app(): void
    {
        SupportAgent::fake([self::AnswerText]);

        AnswerQuestion::make()->handle('Why is my fare higher?');

        SupportAgent::assertPromptedTimes(1);
        SupportAgent::assertPrompted('Why is my fare higher?');
        SupportAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $this->assertSame(
                SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->text,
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

    #[Test]
    public function an_exception_that_is_not_an_error_of_the_ai_provider_comes_back_unchanged(): void
    {
        $exception = new RuntimeException('The database is not available.');

        $this->assertSame($exception, AnswerQuestion::providerError($exception));
        $this->assertInstanceOf(AiProviderTimeoutException::class, AnswerQuestion::providerError(ProviderConnectionException::forProvider('anthropic')));
    }
}
