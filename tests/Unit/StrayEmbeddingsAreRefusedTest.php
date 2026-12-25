<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Embeddings;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The default fake of TestCase refuses an embedding request that no test gave vectors for, before any request.
 */
class StrayEmbeddingsAreRefusedTest extends TestCase
{
    #[Test]
    public function an_embedding_request_without_a_fake_response_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Attempted embedding generation without a fake response.');

        EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Query);
    }

    #[Test]
    public function the_default_fake_of_the_sdk_returns_a_random_vector_for_the_same_text(): void
    {
        Embeddings::fake();

        $first = EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Document)->vectors[0];
        // The cache would give the first vector again.
        Cache::flush();
        $second = EmbedTexts::make()->handle(['How do I pay it?'], EmbeddingPurpose::Document)->vectors[0];

        $this->assertNotSame($first, $second, 'With random vectors, a search test passes or fails by chance.');
    }
}
