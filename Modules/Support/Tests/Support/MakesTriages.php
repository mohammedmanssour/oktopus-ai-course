<?php

namespace Modules\Support\Tests\Support;

use Illuminate\Support\Collection;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\Responses\StructuredTextResponse;
use Modules\Support\Data\AgentResponseMetaData;
use Modules\Support\Data\TriageData;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Exceptions\TriageNotValidException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Prompts\TriagePrompt;
use Modules\Users\Enums\Channel;

/**
 * Builds the triage of a model for a test, so no test calls the AI provider.
 */
trait MakesTriages
{
    /** The text of a support request with the two amounts of triageAnswer(). */
    protected const string FareText = 'The app said 90.40 AED when I booked, but I paid 100.90. Why is the final fare higher than the estimate?';

    /**
     * The array that the model wrote for a support request about a fare. Each test changes the keys it is about.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    protected function triageAnswer(array $answer = []): array
    {
        return [
            'category' => 'fare',
            'priority' => 'normal',
            'language' => 'en',
            'summary' => 'Rider asks why the final fare of 100.90 AED is higher than the estimate of 90.40 AED.',
            'is_safety_report' => false,
            'amounts' => [
                ['value' => 9040, 'currency' => 'AED', 'label' => 'estimate'],
                ['value' => 10090, 'currency' => null, 'label' => 'final_fare'],
            ],
            ...$answer,
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    protected function triage(array $answer = [], int $inputTokens = 2335, int $outputTokens = 146): TriageData
    {
        return TriageData::fromArray([
            ...$this->triageAnswer($answer),
            'meta' => $this->triageMeta($inputTokens, $outputTokens),
        ]);
    }

    /**
     * The exception of an answer that is not valid, with its usage.
     *
     * @param  list<string>  $fields
     */
    protected function notValid(
        TriageFailureReason $reason = TriageFailureReason::NotValid,
        array $fields = ['summary'],
        int $inputTokens = 2335,
        int $outputTokens = 146,
    ): TriageNotValidException {
        return new TriageNotValidException($reason, $fields, AgentResponseMetaData::fromArray($this->triageMeta($inputTokens, $outputTokens)));
    }

    /**
     * The response that the fake of SupportRequestTriageAgent returns for one answer, with the model and the
     * tokens that the test gives. A plain array in the fake gives the model of the call and zero tokens.
     *
     * @param  array<string, mixed>  $answer
     */
    protected function fakeTriageResponse(array $answer = [], int $inputTokens = 2335, int $outputTokens = 146): StructuredTextResponse
    {
        $structured = $this->triageAnswer($answer);

        return new StructuredTextResponse(
            $structured,
            (string) json_encode($structured),
            new TextUsage($inputTokens, $outputTokens),
            new Meta('anthropic', 'claude-sonnet-5-5'),
        );
    }

    /**
     * The response of the SDK for one answer of the model, with the reason that the answer stopped. It is the
     * object that the SDK builds from the HTTP response of the AI provider: no request is made.
     *
     * @param  array<mixed>  $structured  what the SDK decoded: an empty array for JSON that is cut
     */
    protected function structuredResponse(array $structured, FinishReason $finishReason = FinishReason::Stop, int $outputTokens = 146): StructuredAgentResponse
    {
        $usage = new TextUsage(2335, $outputTokens);
        $meta = new Meta('anthropic', 'claude-sonnet-5-5');

        $response = new StructuredAgentResponse('invocation-1', $structured, (string) json_encode($structured), $usage, $meta);
        $response->steps = new Collection([new Step('', [], [], $finishReason, $usage, $meta, '', [])]);

        return $response;
    }

    /**
     * A support request whose text has the two amounts of triageAnswer().
     */
    protected function fareSupportRequest(): SupportRequest
    {
        return SupportRequest::factory()->create(['body' => self::FareText]);
    }

    /**
     * The prompt of a triage for the support request of fareSupportRequest(), from an unsaved support request:
     * a test of WriteTriage needs no database.
     */
    protected function farePrompt(): string
    {
        return TriagePrompt::for(new SupportRequest(['channel' => Channel::UserApp, 'body' => self::FareText]));
    }

    /**
     * @return array{model: string, input_tokens: int, output_tokens: int, is_complete: bool}
     */
    private function triageMeta(int $inputTokens, int $outputTokens): array
    {
        return [
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'is_complete' => true,
        ];
    }
}
