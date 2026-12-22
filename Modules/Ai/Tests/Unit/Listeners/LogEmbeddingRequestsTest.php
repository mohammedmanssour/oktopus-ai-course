<?php

namespace Modules\Ai\Tests\Unit\Listeners;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LogEmbeddingRequestsTest extends TestCase
{
    #[Test]
    public function a_request_writes_one_line_with_the_model_the_input_type_the_tokens_the_cost_and_the_duration(): void
    {
        $log = Log::spy();
        Embeddings::fake([new EmbeddingsResponse([FakeVectors::vector([1, 0]), FakeVectors::vector([0, 1])], new Usage(1500), new Meta('voyageai', 'voyage-4'))]);

        EmbedTexts::make()->handle(['Settle an unpaid trip', 'Cancel a trip as a rider'], EmbeddingPurpose::Document);

        $log->shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'An embedding request ended.'
            && is_string($context['invocation_id'])
            && $context['provider'] === 'voyageai'
            && $context['model'] === 'voyage-4'
            && $context['input_type'] === 'document'
            && $context['texts'] === 2
            && is_int($context['duration_ms']) && $context['duration_ms'] >= 0
            && $context['tokens'] === 1500
            // 1,500 tokens at $0.06 for one million.
            && $context['cost_usd'] === 0.00009
            && count($context) === 8);
    }

    #[Test]
    public function a_request_without_an_input_type_logs_none(): void
    {
        $log = Log::spy();
        FakeVectors::fake(['How do I pay it?' => [1, 0]]);

        Embeddings::for(['How do I pay it?'])->generate();

        $log->shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['input_type'] === null
            && $context['model'] === 'voyage-4');
    }

    #[Test]
    public function a_failed_request_writes_a_warning_with_the_class_of_the_error_and_no_text(): void
    {
        $log = Log::spy();
        Embeddings::fake(fn () => throw RateLimitedException::forProvider('voyageai'));

        try {
            EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Query);
        } catch (AiProviderUnavailableException) {
        }

        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'An embedding request failed.'
            && $context['input_type'] === 'query'
            && $context['texts'] === 1
            && is_int($context['duration_ms'])
            && $context['error'] === RateLimitedException::class
            && ! str_contains((string) json_encode($context), 'pay'));
        $log->shouldNotHaveReceived('info');
    }
}
