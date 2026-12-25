<?php

namespace Modules\Ai\Tests\Unit\Enums;

use Modules\Ai\Enums\EmbeddingPurpose;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmbeddingPurposeTest extends TestCase
{
    #[Test]
    public function each_purpose_sends_its_input_type_and_refuses_a_text_above_the_maximum_input(): void
    {
        $this->assertSame(['input_type' => 'document', 'truncation' => false], EmbeddingPurpose::Document->providerOptions());
        $this->assertSame(['input_type' => 'query', 'truncation' => false], EmbeddingPurpose::Query->providerOptions());
    }

    #[Test]
    public function a_query_fails_faster_than_a_batch_of_documents(): void
    {
        $this->assertSame(5, EmbeddingPurpose::Query->timeoutSeconds());
        $this->assertSame(30, EmbeddingPurpose::Document->timeoutSeconds());
    }

    #[Test]
    public function each_purpose_has_its_own_lifetime_in_the_cache(): void
    {
        config(['ai.caching.embeddings.query_seconds' => 10, 'ai.caching.embeddings.document_seconds' => 20]);

        $this->assertSame(10, EmbeddingPurpose::Query->cacheSeconds());
        $this->assertSame(20, EmbeddingPurpose::Document->cacheSeconds());
    }
}
