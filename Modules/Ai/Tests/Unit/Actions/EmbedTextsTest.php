<?php

namespace Modules\Ai\Tests\Unit\Actions;

use ArrayObject;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Exceptions\EmbeddingInputTooLargeException;
use Modules\Ai\Exceptions\ModelPriceUnknownException;
use Modules\Ai\Support\Pricing;
use Modules\Ai\Tests\Support\FakeVectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

class EmbedTextsTest extends TestCase
{
    #[Test]
    public function the_configuration_fixes_one_provider_one_model_and_one_number_of_dimensions_with_a_price(): void
    {
        $this->assertSame('voyageai', config('ai.default_for_embeddings'));
        $this->assertSame('voyage-4', config('ai.providers.voyageai.models.embeddings.default'));
        $this->assertSame(1024, config('ai.providers.voyageai.models.embeddings.dimensions'));
        $this->assertTrue(app(Pricing::class)->knowsEmbeddingModel('voyage-4'));
    }

    #[Test]
    #[DataProvider('purposes')]
    public function the_request_names_the_provider_the_model_the_dimensions_and_the_options_of_the_purpose(EmbeddingPurpose $purpose, string $inputType, int $timeout): void
    {
        FakeVectors::fake(['How do I pay it?' => [1, 0]]);

        EmbedTexts::make()->handle(['How do I pay it?'], $purpose);

        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->provider->name() === 'voyageai'
            && $prompt->model === 'voyage-4'
            && $prompt->dimensions === 1024
            && $prompt->inputs === ['How do I pay it?']
            && $prompt->providerOptions === ['input_type' => $inputType, 'truncation' => false]
            && $prompt->timeout === $timeout);
    }

    /**
     * @return array<string, array{EmbeddingPurpose, string, int}>
     */
    public static function purposes(): array
    {
        return [
            'a query' => [EmbeddingPurpose::Query, 'query', 5],
            'a document' => [EmbeddingPurpose::Document, 'document', 30],
        ];
    }

    #[Test]
    public function it_returns_one_vector_for_each_text_in_the_sequence_of_the_texts_with_the_tokens_and_the_cost(): void
    {
        $settle = FakeVectors::vector([1, 0]);
        $cancel = FakeVectors::vector([0, 1]);
        Embeddings::fake([new EmbeddingsResponse([$settle, $cancel], new Usage(120), new Meta('voyageai', 'voyage-4'))]);

        $result = EmbedTexts::make()->handle(['Settle an unpaid trip', 'Cancel a trip as a rider'], EmbeddingPurpose::Document);

        $this->assertSame([$settle, $cancel], $result->vectors);
        $this->assertSame('voyage-4', $result->model);
        $this->assertSame(1024, $result->dimensions);
        $this->assertSame(120, $result->tokens);
        // 120 tokens at $0.06 for one million.
        $this->assertEqualsWithDelta(0.0000072, $result->cost_usd, 1e-12);
    }

    #[Test]
    public function an_empty_list_is_refused_before_the_request(): void
    {
        $this->assertRefusedBeforeTheRequest(InvalidArgumentException::class, 'Give at least one text to embed.', []);
    }

    #[Test]
    public function an_empty_text_is_refused_before_the_request(): void
    {
        $this->assertRefusedBeforeTheRequest(InvalidArgumentException::class, 'The text at index 1 is empty. An empty text has no meaning to embed.', ['How do I pay it?', "  \n"]);
    }

    #[Test]
    public function a_model_with_no_price_is_refused_before_the_request(): void
    {
        config(['prices.embedding_models' => []]);

        $this->assertRefusedBeforeTheRequest(ModelPriceUnknownException::class, 'No price is known for the model voyage-4.', ['How do I pay it?']);
    }

    #[Test]
    public function a_text_above_the_maximum_input_of_the_model_is_refused_before_the_request(): void
    {
        // 31,901 bytes and the instruction of 100 tokens: one token above the limit of 32,000.
        $this->assertRefusedBeforeTheRequest(
            EmbeddingInputTooLargeException::class,
            'The text at index 1 can have up to 32,001 tokens, and the embedding model takes 32,000. Divide the text before its embedding.',
            ['How do I pay it?', str_repeat('a', 31_901)],
        );
    }

    #[Test]
    public function a_text_at_the_maximum_input_of_the_model_is_sent(): void
    {
        Embeddings::fake(fn (EmbeddingsPrompt $prompt): array => [FakeVectors::vector([1, 0])]);

        $result = EmbedTexts::make()->handle([str_repeat('a', 31_900)], EmbeddingPurpose::Document);

        $this->assertCount(1, $result->vectors);
    }

    #[Test]
    public function a_request_with_more_texts_than_one_request_takes_is_refused_before_the_request(): void
    {
        config(['ai.providers.voyageai.models.embeddings.max_request_texts' => 1]);

        $this->assertRefusedBeforeTheRequest(
            EmbeddingInputTooLargeException::class,
            'The request has 2 texts with up to 232 tokens, and one request takes 1 texts and 320,000 tokens. Send the texts in batches.',
            ['How do I pay it?', 'How do I pay it?'],
        );
    }

    #[Test]
    public function a_request_with_more_tokens_than_one_request_takes_is_refused_before_the_request(): void
    {
        // 11 texts of 29,900 bytes: each one fits, and together they can have 330,000 tokens.
        $this->assertRefusedBeforeTheRequest(
            EmbeddingInputTooLargeException::class,
            'The request has 11 texts with up to 330,000 tokens, and one request takes 1,000 texts and 320,000 tokens.',
            array_fill(0, 11, str_repeat('a', 29_900)),
        );
    }

    /**
     * @param  class-string<Throwable>  $expected
     */
    #[Test]
    #[DataProvider('providerErrors')]
    public function a_provider_error_becomes_the_exception_of_the_app(Throwable $error, string $expected): void
    {
        Embeddings::fake(fn () => throw $error);

        try {
            EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Query);
            $this->fail('The provider error was not thrown.');
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            $this->assertInstanceOf($expected, $exception);
            $this->assertSame($error, $exception->getPrevious());
        }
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

    #[Test]
    public function a_response_with_a_vector_too_few_is_refused(): void
    {
        Embeddings::fake([[FakeVectors::vector([1, 0])]]);

        $this->expectException(AiProviderUnavailableException::class);

        EmbedTexts::make()->handle(['Settle an unpaid trip', 'Cancel a trip as a rider'], EmbeddingPurpose::Document);
    }

    #[Test]
    public function a_vector_with_the_wrong_number_of_dimensions_is_refused(): void
    {
        Embeddings::fake([[FakeVectors::vector([1, 0], 512)]]);

        try {
            EmbedTexts::make()->handle(['Settle an unpaid trip'], EmbeddingPurpose::Document);
            $this->fail('The wrong vector was accepted.');
        } catch (AiProviderUnavailableException $exception) {
            $this->assertSame('The vector at index 0 has 512 numbers, not 1024.', $exception->getPrevious()?->getMessage());
        }
    }

    #[Test]
    public function a_repeated_text_is_read_from_the_cache_and_the_two_purposes_have_different_keys(): void
    {
        $inputTypes = $this->recordRequests();

        $first = EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Query);
        $second = EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Query);
        $document = EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Document);
        $again = EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Document);

        $this->assertSame(['query', 'document'], $inputTypes->getArrayCopy());
        $this->assertSame([1, 0, 1, 0], [$first->sent, $second->sent, $document->sent, $again->sent]);
        $this->assertSame([40, 0], [$document->tokens, $again->tokens]);
        $this->assertEquals($first->vectors, $second->vectors);
        $this->assertSame(40, $first->tokens);
        $this->assertSame(0, $second->tokens);
        $this->assertSame(0.0, $second->cost_usd);
    }

    #[Test]
    public function only_the_texts_that_are_not_in_the_cache_are_sent_and_the_vectors_keep_the_sequence_of_the_texts(): void
    {
        FakeVectors::fake(['first' => [1, 0], 'second' => [0, 1], 'third' => [1, 1]]);
        EmbedTexts::make()->handle(['second'], EmbeddingPurpose::Document);

        $embedded = EmbedTexts::make()->handle(['first', 'second', 'third'], EmbeddingPurpose::Document);

        $this->assertSame(2, $embedded->sent);
        $this->assertEquals([FakeVectors::vector([1, 0]), FakeVectors::vector([0, 1]), FakeVectors::vector([1, 1])], $embedded->vectors);
    }

    #[Test]
    public function the_cache_of_a_query_ends_after_its_lifetime_and_its_key_holds_no_text(): void
    {
        config(['ai.caching.embeddings.query_seconds' => 3600]);
        $inputTypes = $this->recordRequests();

        EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Query);
        $this->travel(3599)->seconds();
        EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Query);
        $this->travel(2)->seconds();
        EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Query);

        $this->assertCount(2, $inputTypes);

        $store = Cache::store('array')->getStore();
        assert($store instanceof ArrayStore);
        $keys = array_map(strval(...), array_keys($store->all()));
        $this->assertCount(1, $keys);
        $this->assertMatchesRegularExpression('/^laravel-embeddings:[0-9a-f]{64}$/', $keys[0]);
    }

    /**
     * Fakes the embeddings with 40 tokens for each request, and records the input type of each request that reaches
     * the fake. A request that the cache answers does not reach it.
     *
     * @return ArrayObject<int, string>
     */
    private function recordRequests(): ArrayObject
    {
        $inputTypes = new ArrayObject;

        Embeddings::fake(function (EmbeddingsPrompt $prompt) use ($inputTypes): EmbeddingsResponse {
            $inputTypes[] = $prompt->providerOptions['input_type'];

            return new EmbeddingsResponse([FakeVectors::vector([1, 0])], new Usage(40), new Meta('voyageai', 'voyage-4'));
        });

        return $inputTypes;
    }

    /**
     * @param  class-string<Throwable>  $exception
     * @param  non-empty-string  $message
     * @param  list<string>  $texts
     */
    private function assertRefusedBeforeTheRequest(string $exception, string $message, array $texts): void
    {
        FakeVectors::fake(['How do I pay it?' => [1, 0]]);

        try {
            EmbedTexts::make()->handle($texts, EmbeddingPurpose::Query);
            $this->fail('The texts were not refused.');
        } catch (Throwable $thrown) {
            $this->assertInstanceOf($exception, $thrown);
            $this->assertStringStartsWith($message, $thrown->getMessage());
        }

        Embeddings::assertNothingGenerated();
    }
}
