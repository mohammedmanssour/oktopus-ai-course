<?php

namespace Modules\Ai\Tests\Unit\Actions;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Ai\Ai;
use Laravel\Ai\AiManager;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\RerankingPrompt;
use Laravel\Ai\Reranking;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\RankedDocument;
use Laravel\Ai\Responses\Data\RerankingUsage;
use Laravel\Ai\Responses\RerankingResponse;
use Modules\Ai\Actions\RerankTexts;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Exceptions\ModelPriceUnknownException;
use Modules\Ai\Exceptions\RerankingInputTooLargeException;
use Modules\Ai\Support\Pricing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

class RerankTextsTest extends TestCase
{
    private const string QUERY = 'How do I pay it?';

    private const array TEXTS = ['Cancel a trip.', 'Tap Pay.', 'Add a card.'];

    #[Test]
    public function the_configuration_names_one_provider_and_one_model_with_a_price(): void
    {
        $this->assertSame('voyageai', config('ai.default_for_reranking'));
        $this->assertSame('rerank-3', RerankTexts::model());
        $this->assertTrue(app(Pricing::class)->knowsRerankingModel('rerank-3'));
    }

    #[Test]
    public function each_text_gets_its_score_by_its_index_with_the_best_first_and_the_cost(): void
    {
        $this->fakeScores([0 => 0.2, 2 => 0.4, 1 => 0.9], tokens: 3_000);

        $result = RerankTexts::make()->handle(self::QUERY, self::TEXTS, 3);

        $this->assertSame([1 => 0.9, 2 => 0.4, 0 => 0.2], $result->scores);
        $this->assertSame(['rerank-3', false, 3_000], [$result->model, $result->from_cache, $result->tokens]);
        // 3,000 tokens at $0.05 for one million.
        $this->assertEqualsWithDelta(0.00015, $result->cost_usd, 1e-12);
        Reranking::assertReranked(fn (RerankingPrompt $prompt): bool => $prompt->provider->name() === 'voyageai'
            && $prompt->model === 'rerank-3'
            && $prompt->query === self::QUERY
            && $prompt->documents === self::TEXTS
            && $prompt->timeout === 3
            && $prompt->providerOptions === ['truncation' => false]);
    }

    #[Test]
    public function a_repeated_request_reads_its_scores_from_the_cache_and_a_changed_text_or_model_does_not(): void
    {
        $requests = 0;
        Reranking::fake(function (RerankingPrompt $prompt) use (&$requests): RerankingResponse {
            $requests++;

            return $this->response([0 => 0.2, 1 => 0.9, 2 => 0.4], 3_000);
        });

        $first = RerankTexts::make()->handle(self::QUERY, self::TEXTS, 3);
        $second = RerankTexts::make()->handle(self::QUERY, self::TEXTS, 3);

        $this->assertSame(1, $requests);
        $this->assertSame($first->scores, $second->scores);
        $this->assertSame([true, 3_000, 0.0], [$second->from_cache, $second->tokens, $second->cost_usd]);

        RerankTexts::make()->handle(self::QUERY, ['Cancel a trip.', 'Tap Pay now.', 'Add a card.'], 3);
        config(['ai.providers.voyageai.models.reranking.default' => 'rerank-3-lite']);
        RerankTexts::make()->handle(self::QUERY, self::TEXTS, 3);

        $this->assertSame(3, $requests);
    }

    /**
     * @param  class-string<Throwable>  $expected
     */
    #[Test]
    #[DataProvider('providerErrors')]
    public function a_provider_error_becomes_the_exception_of_the_app_and_is_not_cached(Throwable $error, string $expected): void
    {
        Reranking::fake(fn () => throw $error);

        try {
            RerankTexts::make()->handle(self::QUERY, self::TEXTS, 3);
            $this->fail('The provider error was not thrown.');
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            $this->assertInstanceOf($expected, $exception);
            $this->assertSame($error, $exception->getPrevious());
        }

        $this->fakeScores([0 => 0.2, 1 => 0.9, 2 => 0.4]);
        $this->assertFalse(RerankTexts::make()->handle(self::QUERY, self::TEXTS, 3)->from_cache);
    }

    /**
     * @return array<string, array{Throwable, class-string<Throwable>}>
     */
    public static function providerErrors(): array
    {
        return [
            'no connection or too slow' => [ProviderConnectionException::forProvider('voyageai'), AiProviderTimeoutException::class],
            'a rate limit' => [RateLimitedException::forProvider('voyageai'), AiProviderUnavailableException::class],
            'another error' => [new AiException('The provider failed.'), AiProviderUnavailableException::class],
        ];
    }

    /**
     * @param  list<int>  $indexes
     */
    #[Test]
    #[DataProvider('wrongIndexes')]
    public function a_response_without_each_index_one_time_is_refused(array $indexes): void
    {
        Reranking::fake([new RerankingResponse(array_map(fn (int $index): RankedDocument => new RankedDocument($index, 'text', 0.5), $indexes), new RerankingUsage(10), new Meta('voyageai', 'rerank-3'))]);

        $this->expectException(AiProviderUnavailableException::class);

        RerankTexts::make()->handle(self::QUERY, self::TEXTS, 3);
    }

    /**
     * @return array<string, array{list<int>}>
     */
    public static function wrongIndexes(): array
    {
        return [
            'a missing index' => [[0, 1]],
            'an index two times' => [[0, 1, 1]],
            'an index two times and each index' => [[0, 1, 2, 2]],
            'an index of no text' => [[0, 1, 7]],
        ];
    }

    /**
     * The real gateway of the SDK reads the document by the index of the response, before the check of this action.
     *
     * @param  array<string, mixed>  $body
     */
    #[Test]
    #[DataProvider('wrongBodies')]
    public function a_wrong_body_of_the_provider_is_a_failure_of_the_provider_and_not_a_php_error(array $body): void
    {
        $this->app->forgetInstance(AiManager::class);
        Ai::clearResolvedInstances();
        config(['ai.providers.voyageai.key' => 'a-test-key']);
        Http::fake(['api.voyageai.com/*' => Http::response($body)]);

        try {
            RerankTexts::make()->handle(self::QUERY, self::TEXTS, 3);
            $this->fail('The wrong body was accepted.');
        } catch (AiProviderUnavailableException) {
            Http::assertSent(fn (Request $request): bool => $request['truncation'] === false && $request['model'] === 'rerank-3' && $request['documents'] === self::TEXTS);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function wrongBodies(): array
    {
        return [
            'an index of no document' => [['data' => [['index' => 9, 'relevance_score' => 0.9]], 'usage' => ['total_tokens' => 10]]],
            'a score that is null' => [['data' => [['index' => 0, 'relevance_score' => null]], 'usage' => ['total_tokens' => 10]]],
            'no list' => [['message' => 'ok']],
        ];
    }

    /**
     * @param  list<string>  $texts
     * @param  class-string<Throwable>  $exception
     * @param  array<string, mixed>  $config
     */
    #[Test]
    #[DataProvider('refused')]
    public function a_request_that_cannot_work_is_refused_before_it_is_sent(string $query, array $texts, string $exception, string $message, array $config = []): void
    {
        config($config);

        try {
            RerankTexts::make()->handle($query, $texts, 3);
            $this->fail('The request was not refused.');
        } catch (Throwable $thrown) {
            $this->assertInstanceOf($exception, $thrown);
            $this->assertSame($message, $thrown->getMessage());
        }

        Reranking::assertNothingReranked();
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: class-string<Throwable>, 3: string, 4?: array<string, mixed>}>
     */
    public static function refused(): array
    {
        $limits = 'ai.providers.voyageai.models.reranking';

        return [
            'no query' => ['  ', self::TEXTS, InvalidArgumentException::class, 'Give a query to rerank for.'],
            'no text' => [self::QUERY, [], InvalidArgumentException::class, 'Give at least one text to rerank.'],
            'an empty text' => [self::QUERY, ['Tap Pay.', " \n"], InvalidArgumentException::class, 'The text at index 1 is empty. An empty text has no score.'],
            'a model with no price' => [self::QUERY, self::TEXTS, ModelPriceUnknownException::class, 'No price is known for the model rerank-9. Add it to Modules/Ai/config/prices.php with the date you read it.', ["{$limits}.default" => 'rerank-9']],
            // 7,901 bytes and the margin of 100.
            'a query that is too long' => [str_repeat('a', 7_901), self::TEXTS, RerankingInputTooLargeException::class, 'The query can have up to 8,001 tokens, and the reranking model takes 8,000.'],
            // The query has 116 tokens at most.
            'a document that is too long' => [self::QUERY, [str_repeat('a', 31_785)], RerankingInputTooLargeException::class, 'The query with the document at index 0 can have up to 32,001 tokens, and the reranking model takes 32,000.'],
            'too many documents' => [self::QUERY, self::TEXTS, RerankingInputTooLargeException::class, 'The request can have up to 3 documents, and the reranking model takes 2.', ["{$limits}.max_request_documents" => 2]],
            // The query counts for each document: 3 x 116, 3 x 100, and the 33 bytes of the texts.
            'too many tokens' => [self::QUERY, self::TEXTS, RerankingInputTooLargeException::class, 'The request can have up to 681 tokens, and the reranking model takes 680.', ["{$limits}.max_request_tokens" => 680]],
        ];
    }

    /**
     * @param  array<int, float>  $scores  by index
     */
    private function fakeScores(array $scores, int $tokens = 100): void
    {
        Reranking::fake([$this->response($scores, $tokens)]);
    }

    /**
     * @param  array<int, float>  $scores  by index
     */
    private function response(array $scores, int $tokens): RerankingResponse
    {
        return new RerankingResponse(
            array_map(fn (int $index, float $score): RankedDocument => new RankedDocument($index, self::TEXTS[$index], $score), array_keys($scores), $scores),
            new RerankingUsage($tokens),
            new Meta('voyageai', 'rerank-3'),
        );
    }
}
