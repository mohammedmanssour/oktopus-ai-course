<?php

namespace Modules\Support\Tests\Support;

use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\TextResponse;
use Modules\Support\Data\AnswerData;

/**
 * Builds the answer of a model for a test, so no test calls the AI provider.
 */
trait MakesAnswers
{
    /** The text that the model wrote in each answer of these helpers. */
    protected const string AnswerText = 'The final fare uses the real time of the trip.';

    /**
     * The answer that AnswerQuestion returns, with its meta. A test of the action above it uses this one.
     * An answer without tools has one step and no tool call.
     */
    protected function answer(int $inputTokens = 65, int $outputTokens = 596, bool $isComplete = true, bool $reachedStepLimit = false): AnswerData
    {
        return AnswerData::fromArray([
            'text' => self::AnswerText,
            'meta' => [
                'model' => 'claude-sonnet-5-5',
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'is_complete' => $isComplete,
                'steps' => 1,
                'tool_calls' => 0,
                'reached_step_limit' => $reachedStepLimit,
            ],
        ]);
    }

    /**
     * The response that the fake of SupportAgent returns for one answer, with the model and the tokens that
     * the test gives. A plain string in the fake gives the model of the call and zero tokens.
     */
    protected function textResponse(string $text = self::AnswerText, int $inputTokens = 65, int $outputTokens = 596): TextResponse
    {
        return new TextResponse($text, new TextUsage($inputTokens, $outputTokens), new Meta('anthropic', 'claude-sonnet-5-5'));
    }

    /**
     * The response of the SDK for one answer of the model, with the reason that the answer stopped. The fake
     * cannot stop an answer at the output limit, so a test of a cut answer builds the response by hand, as the
     * SDK builds it from the HTTP response of the AI provider.
     */
    protected function agentResponse(string $text = self::AnswerText, FinishReason $finishReason = FinishReason::Stop, int $inputTokens = 65, int $outputTokens = 596): AgentResponse
    {
        $usage = new TextUsage($inputTokens, $outputTokens);
        $meta = new Meta('anthropic', 'claude-sonnet-5-5');

        $response = new AgentResponse('invocation-1', $text, $usage, $meta);
        $response->steps = new Collection([new Step($text, [], [], $finishReason, $usage, $meta, '', [])]);

        return $response;
    }

    /**
     * The response of the SDK for an answer with one tool call: a first step that asked for the tool, and a
     * second step that wrote the text. The usage of the response is the sum of the two steps, as the SDK adds it.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function agentResponseWithToolCall(string $tool, array $arguments, string $result, string $text = self::AnswerText): AgentResponse
    {
        $meta = new Meta('anthropic', 'claude-sonnet-5-5');
        $toolCall = new ToolCall('call-1', $tool, $arguments);
        $toolResult = new ToolResult('call-1', $tool, $arguments, $result);
        $firstStep = new Step('', [$toolCall], [$toolResult], FinishReason::ToolCalls, new TextUsage(2500, 60), $meta, '', []);
        $secondStep = new Step($text, [], [], FinishReason::Stop, new TextUsage(3200, 150), $meta, '', []);

        $response = new AgentResponse('invocation-1', $text, new TextUsage(5700, 210), $meta);
        $response->steps = new Collection([$firstStep, $secondStep]);

        $response->withToolCallsAndResults(new Collection([$toolCall]), new Collection([$toolResult]));

        return $response;
    }

    /**
     * A history of one turn without tools: the prompt, and the answer.
     *
     * @return list<Message>
     */
    protected function oneTurn(string $prompt, string $answer): array
    {
        return [new UserMessage($prompt), new AssistantMessage($answer)];
    }
}
