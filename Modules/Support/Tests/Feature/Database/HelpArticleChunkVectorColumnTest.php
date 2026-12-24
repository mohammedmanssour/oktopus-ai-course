<?php

namespace Modules\Support\Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Models\HelpArticleChunk;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The column `help_article_chunks.embedding` in the real database: the type that pgvector gives it, and the index.
 */
class HelpArticleChunkVectorColumnTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_column_has_the_dimensions_of_the_configuration(): void
    {
        $type = DB::scalar("select format_type(atttypid, atttypmod) from pg_attribute where attrelid = 'help_article_chunks'::regclass and attname = 'embedding'");

        $this->assertSame(sprintf('vector(%d)', config('ai.providers.voyageai.models.embeddings.dimensions')), $type);
    }

    #[Test]
    public function the_database_refuses_a_vector_with_a_different_number_of_dimensions(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('expected 1024 dimensions, not 512');

        HelpArticleChunk::factory()->withVector(FakeVectors::vector([1, 0], 512))->create();
    }

    #[Test]
    public function a_stored_vector_is_read_back_with_the_same_numbers(): void
    {
        $vector = FakeVectors::vector([0.3, -0.5, 0.8]);

        $chunk = HelpArticleChunk::factory()->withVector($vector)->create();

        // pgvector stores each number as a 4-byte float, so the last digits of a PHP float can change.
        $this->assertEqualsWithDelta($vector, $chunk->refresh()->embedding, 1e-7);
    }

    #[Test]
    public function the_index_is_hnsw_with_the_cosine_distance_of_the_search(): void
    {
        $definition = DB::scalar("select indexdef from pg_indexes where tablename = 'help_article_chunks' and indexname = 'help_article_chunks_embedding_vectorindex'");

        $this->assertSame('CREATE INDEX help_article_chunks_embedding_vectorindex ON public.help_article_chunks USING hnsw (embedding vector_cosine_ops)', $definition);
    }

    #[Test]
    public function the_help_articles_have_no_vector_column(): void
    {
        $this->assertFalse(Schema::hasColumn('help_articles', 'embedding'));
        $this->assertFalse(Schema::hasColumn('help_articles', 'embedding_model'));
    }
}
