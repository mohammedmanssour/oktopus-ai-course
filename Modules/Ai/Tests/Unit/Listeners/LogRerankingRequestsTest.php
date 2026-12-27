<?php

namespace Modules\Ai\Tests\Unit\Listeners;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Reranking;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\RankedDocument;
use Laravel\Ai\Responses\Data\RerankingUsage;
use Laravel\Ai\Responses\RerankingResponse;
use Modules\Ai\Actions\RerankTexts;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Listeners\LogRerankingRequests;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LogRerankingRequestsTest extends TestCase
{
    #[Test]
    public function a_request_writes_one_line_with_the_count_of_documents_the_tokens_the_cost_and_no_text(): void
    {
        $log = Log::spy();
        Reranking::fake([new RerankingResponse([new RankedDocument(1, 'Tap Pay.', 0.9), new RankedDocument(0, 'Add a card.', 0.2)], new RerankingUsage(3_000), new Meta('voyageai', 'rerank-3'))]);

        RerankTexts::make()->handle('How do I pay it?', ['Add a card.', 'Tap Pay.'], 3);
        RerankTexts::make()->handle('How do I pay it?', ['Add a card.', 'Tap Pay.'], 3);

        $log->shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'A reranking request ended.'
            && is_string($context['invocation_id'])
            && [$context['provider'], $context['model'], $context['documents'], $context['tokens'], $context['cost_usd']] === ['voyageai', 'rerank-3', 2, 3_000, 0.00015]
            && is_int($context['duration_ms'])
            && count($context) === 7);
        $this->assertSame(3_000, app(LogRerankingRequests::class)->tokens, 'Scores from the cache are not paid.');
    }

    #[Test]
    public function a_failed_request_writes_a_warning_with_the_class_of_the_error_and_no_text(): void
    {
        $log = Log::spy();
        Reranking::fake(fn () => throw RateLimitedException::forProvider('voyageai'));

        try {
            RerankTexts::make()->handle('How do I pay it?', ['Add a card.', 'Tap Pay.'], 3);
        } catch (AiProviderUnavailableException) {
        }

        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'A reranking request failed.'
            && $context['documents'] === 2
            && $context['error'] === RateLimitedException::class
            && ! str_contains((string) json_encode($context), 'pay'));
        $log->shouldNotHaveReceived('info');
    }
}
