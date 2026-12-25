<?php

namespace Modules\Support\Tests\Unit\Actions;

use ArrayObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\IngestHelpArticle;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\FixedSizeChunker;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\HelpArticles\MarkdownChunker;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The test binds the chunker that counts characters: it has a size of 40 characters and an overlap of 10, so a body of three short sentences gives three chunks.
 * The vectors are fixed directions (FakeVectors): one for each embedded text, which is the title of the factory and
 * then the chunk.
 */
class IngestHelpArticleTest extends TestCase
{
    use RefreshDatabase;

    private const string BODY = "Open the trip in the app.\n\nSelect a card or cash.\n\nTap Pay to settle the trip.";

    /** The chunks of BODY with the chunker of setUp(). */
    private const array CHUNKS = ["Open the trip in the app.\n\nSelect a card", "a card or cash.\n\nTap Pay to settle the", 'settle the trip.'];

    /** The context header of each chunk: the chunker of setUp() reads no heading, so it is the title of the factory. */
    private const string HEADER = "Pay for an unpaid trip\n\n";

    private bool $workerStops = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(Chunker::class, fn (): FixedSizeChunker => new FixedSizeChunker(40, 10));
        FakeVectors::fake([self::HEADER.self::CHUNKS[0] => [1, 0], self::HEADER.self::CHUNKS[1] => [0, 1], self::HEADER.self::CHUNKS[2] => [0, 0, 1]]);
    }

    #[Test]
    public function it_writes_one_row_for_each_chunk_with_its_vector_its_model_and_the_audience_and_the_hash_of_the_article(): void
    {
        $article = HelpArticle::factory()->forAudience(HelpArticleAudience::Driver)->create(['slug' => 'pay-an-unpaid-trip', 'body' => self::BODY]);

        $result = IngestHelpArticle::make()->handle($article);

        $this->assertSame(['pay-an-unpaid-trip', 3, true, 1], [$result->slug, $result->chunks, $result->written, $result->requests]);
        $chunks = $article->chunks()->get();
        $this->assertSame(self::CHUNKS, $chunks->pluck('content')->all());
        $this->assertSame([0, 1, 2], $chunks->pluck('position')->all());
        $this->assertEqualsWithDelta(FakeVectors::vector([0, 1]), $chunks[1]->embedding, 1e-6);

        foreach ($chunks as $chunk) {
            $this->assertSame(['voyage-4', HelpArticleAudience::Driver, $article->content_hash], [$chunk->embedding_model, $chunk->audience, $chunk->article_hash]);
        }

        $this->assertSame(1, HelpArticle::query()->withCurrentChunks()->count());
    }

    #[Test]
    public function the_chunks_of_one_article_go_to_the_provider_in_one_request_as_documents(): void
    {
        IngestHelpArticle::make()->handle(HelpArticle::factory()->create(['body' => self::BODY]));

        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs === array_map(fn (string $chunk): string => self::HEADER.$chunk, self::CHUNKS)
            && $prompt->providerOptions['input_type'] === 'document');
    }

    #[Test]
    public function each_chunk_has_its_section_and_its_chunker_and_the_title_and_the_heading_are_only_in_the_embedded_text(): void
    {
        $this->app->bind(Chunker::class, fn (): MarkdownChunker => new MarkdownChunker(400));
        FakeVectors::fake(["Cancel a trip\n\nYou can cancel it." => [1, 0], "Cancel a trip > The cost\n\n## The cost\n\nIt costs nothing." => [0, 1]]);
        $article = HelpArticle::factory()->create(['title' => 'Cancel a trip', 'body' => "You can cancel it.\n\n## The cost\n\nIt costs nothing."]);

        IngestHelpArticle::make()->handle($article);

        $chunks = $article->chunks()->get();
        $this->assertSame(['You can cancel it.', "## The cost\n\nIt costs nothing."], $chunks->pluck('content')->all());
        $this->assertSame([null, 'The cost'], $chunks->pluck('heading')->all());
        $this->assertSame([null, 'the-cost'], $chunks->pluck('anchor')->all());
        $this->assertSame([0, 1], $chunks->pluck('section_position')->all());
        $this->assertSame(['chunker=markdown max_tokens=400 min_tokens=0'], $chunks->pluck('chunker')->unique()->all());
        $this->assertEqualsWithDelta(FakeVectors::vector([0, 1]), $chunks[1]->embedding, 1e-6);
    }

    #[Test]
    public function the_text_is_cleaned_before_it_is_divided(): void
    {
        $article = HelpArticle::factory()->create(['body' => "Open the trip\u{200B} in the app.<!-- check this -->\r\n\r\nSelect a card or cash.\n\n\n\nTap Pay to settle the trip."]);

        IngestHelpArticle::make()->handle($article);

        $this->assertSame(self::CHUNKS, $article->chunks()->pluck('content')->all());
    }

    #[Test]
    public function a_second_ingestion_of_the_same_text_keeps_each_vector_and_makes_no_request(): void
    {
        $article = HelpArticle::factory()->create(['body' => self::BODY]);

        $first = IngestHelpArticle::make()->handle($article);
        $vectors = $article->chunks()->get()->pluck('embedding')->all();
        Cache::flush();
        Embeddings::fake()->preventStrayEmbeddings();
        $second = IngestHelpArticle::make()->handle($article);

        $this->assertSame([0, 3, 1], [$first->kept, $first->embedded, $first->requests]);
        $this->assertSame([3, 0, 0, true], [$second->kept, $second->embedded, $second->requests, $second->written]);
        $this->assertSame([0, 1, 2], $article->chunks()->pluck('position')->all());
        $this->assertEquals($vectors, $article->chunks()->get()->pluck('embedding')->all());
        $this->assertSame($article->chunks()->firstOrFail()->text_hash, IngestHelpArticle::hash(self::HEADER.self::CHUNKS[0]));
    }

    #[Test]
    public function an_article_that_gets_shorter_leaves_no_old_chunk(): void
    {
        [$article] = $this->ingestedArticleWithTwoSections();

        $this->changeBody($article, 'You can cancel it.');
        IngestHelpArticle::make()->handle($article);

        $this->assertSame(['You can cancel it.'], $article->chunks()->pluck('content')->all());
    }

    #[Test]
    public function only_the_changed_section_goes_to_the_provider(): void
    {
        [$article, $requests] = $this->ingestedArticleWithTwoSections();
        Cache::flush();

        $this->changeBody($article, "You can cancel it.\n\n## The cost\n\nIt is free.");
        $result = IngestHelpArticle::make()->handle($article);

        $this->assertSame([1, 1], [$result->kept, $result->embedded]);
        $this->assertSame(["Cancel a trip > The cost\n\n## The cost\n\nIt is free."], $requests[1]);
        $this->assertSame([$article->content_hash], $article->chunks()->pluck('article_hash')->unique()->all());
    }

    #[Test]
    public function a_vector_of_a_different_model_is_not_kept(): void
    {
        [$article, $requests] = $this->ingestedArticleWithTwoSections();
        Cache::flush();
        $article->chunks()->update(['embedding_model' => 'voyage-3.5']);

        $result = IngestHelpArticle::make()->handle($article);

        $this->assertSame([0, 2], [$result->kept, $result->embedded]);
        $this->assertSame(['voyage-4'], $article->chunks()->pluck('embedding_model')->unique()->all());
    }

    #[Test]
    public function a_changed_audience_makes_no_request_and_each_chunk_gets_it(): void
    {
        [$article, $requests] = $this->ingestedArticleWithTwoSections();

        $article->update(['audience' => HelpArticleAudience::Admin, 'content_hash' => HelpArticleFile::hash($article->title, HelpArticleAudience::Admin, $article->body)]);
        IngestHelpArticle::make()->handle($article);

        $this->assertCount(1, $requests);
        $this->assertSame([HelpArticleAudience::Admin, HelpArticleAudience::Admin], $article->chunks()->get()->pluck('audience')->all());
    }

    #[Test]
    public function an_admin_policy_that_became_a_rider_article_is_readable_for_a_rider_after_the_ingestion_with_the_new_text_only(): void
    {
        [$article] = $this->ingestedArticleWithTwoSections();
        $article->chunks()->update(['audience' => HelpArticleAudience::Admin]);
        $this->changeBody($article, 'You can always cancel it.');

        $this->assertSame([], HelpArticleChunk::query()->readableIn(Channel::UserApp)->pluck('content')->all());

        IngestHelpArticle::make()->handle($article);

        $this->assertSame(['You can always cancel it.'], HelpArticleChunk::query()->readableIn(Channel::UserApp)->pluck('content')->all());
    }

    #[Test]
    public function an_error_during_the_write_keeps_the_complete_old_set_and_the_next_try_makes_no_request(): void
    {
        [$article, $requests] = $this->ingestedArticleWithTwoSections();
        $old = $article->chunks()->pluck('content')->all();
        $this->changeBody($article, "You can always cancel it.\n\n## The cost\n\nIt is free.");
        HelpArticleChunk::creating(function (HelpArticleChunk $chunk): void {
            if ($this->workerStops && $chunk->position === 1) {
                throw new RuntimeException('The worker stopped.');
            }
        });

        try {
            IngestHelpArticle::make()->handle($article);
            $this->fail('The write did not stop.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The worker stopped.', $exception->getMessage());
        }

        $this->assertSame($old, $article->chunks()->pluck('content')->all());
        $this->assertCount(2, $requests);

        $this->workerStops = false;
        $result = IngestHelpArticle::make()->handle($article);

        $this->assertCount(2, $requests);
        $this->assertSame([0, 0, 0, true], [$result->kept, $result->embedded, $result->requests, $result->written]);
        $this->assertSame(['You can always cancel it.', "## The cost\n\nIt is free."], $article->chunks()->pluck('content')->all());
    }

    #[Test]
    public function the_request_to_the_provider_is_not_in_the_transaction(): void
    {
        $outside = DB::transactionLevel();
        $level = null;
        Embeddings::fake(function (EmbeddingsPrompt $prompt) use (&$level): array {
            $level = DB::transactionLevel();

            return array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs);
        });

        IngestHelpArticle::make()->handle(HelpArticle::factory()->create(['body' => self::BODY]));

        $this->assertSame($outside, $level);
    }

    #[Test]
    public function two_ingestions_of_one_article_at_the_same_time_give_one_set(): void
    {
        $article = HelpArticle::factory()->create(['body' => self::BODY]);
        $isFirst = true;
        Embeddings::fake(function (EmbeddingsPrompt $prompt) use ($article, &$isFirst): array {
            if ($isFirst) {
                $isFirst = false;
                IngestHelpArticle::make()->handle($article);
            }

            return array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs);
        });

        IngestHelpArticle::make()->handle($article);

        $this->assertSame(self::CHUNKS, $article->chunks()->pluck('content')->all());
    }

    #[Test]
    public function a_changed_article_gets_the_new_chunk_at_each_position(): void
    {
        $article = HelpArticle::factory()->create(['body' => self::BODY]);
        IngestHelpArticle::make()->handle($article);

        FakeVectors::fake([self::HEADER.'Open the trip, and tap Pay.' => [1, 1]]);
        $article->update(['body' => 'Open the trip, and tap Pay.', 'content_hash' => HelpArticleFile::hash($article->title, $article->audience, 'Open the trip, and tap Pay.')]);
        IngestHelpArticle::make()->handle($article);

        $first = $article->chunks()->firstOrFail();
        $this->assertSame(['Open the trip, and tap Pay.', $article->content_hash], [$first->content, $first->article_hash]);
        $this->assertEqualsWithDelta(FakeVectors::vector([1, 1]), $first->embedding, 1e-6);
    }

    #[Test]
    public function an_article_that_changed_during_the_request_gets_nothing(): void
    {
        $article = HelpArticle::factory()->create(['body' => self::BODY]);
        Embeddings::fake(function (EmbeddingsPrompt $prompt) use ($article): array {
            HelpArticle::query()->whereKey($article->id)->update(['content_hash' => str_repeat('0', 64)]);

            return array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs);
        });

        $result = IngestHelpArticle::make()->handle($article);

        $this->assertFalse($result->written);
        $this->assertSame(1, $result->requests);
        $this->assertSame(0, HelpArticleChunk::query()->count());
    }

    #[Test]
    public function an_article_that_was_deleted_during_the_request_gets_nothing(): void
    {
        $article = HelpArticle::factory()->create(['body' => self::BODY]);
        Embeddings::fake(function (EmbeddingsPrompt $prompt) use ($article): array {
            HelpArticle::query()->whereKey($article->id)->delete();

            return array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs);
        });

        $this->assertFalse(IngestHelpArticle::make()->handle($article)->written);
        $this->assertSame(0, HelpArticleChunk::query()->count());
    }

    #[Test]
    public function an_error_of_the_ai_provider_writes_nothing_and_keeps_the_chunks_that_the_article_had(): void
    {
        $article = HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create(['body' => self::BODY]);
        Embeddings::fake(fn () => throw ProviderOverloadedException::forProvider('voyageai'));

        try {
            IngestHelpArticle::make()->handle($article);
            $this->fail('The ingestion did not throw.');
        } catch (AiProviderUnavailableException) {
            $this->assertSame([self::BODY], $article->chunks()->pluck('content')->all());
        }
    }

    #[Test]
    public function an_article_with_more_chunks_than_one_request_takes_makes_more_requests_and_writes_after_the_last(): void
    {
        config(['ai.providers.voyageai.models.embeddings.max_request_texts' => 2]);
        $requests = [];
        Embeddings::fake(function (EmbeddingsPrompt $prompt) use (&$requests): array {
            $requests[] = [count($prompt->inputs), HelpArticleChunk::query()->count()];

            return array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs);
        });

        $result = IngestHelpArticle::make()->handle(HelpArticle::factory()->create(['body' => self::BODY]));

        $this->assertSame([[2, 0], [1, 0]], $requests);
        $this->assertSame([2, 3], [$result->requests, HelpArticleChunk::query()->count()]);
    }

    #[Test]
    public function the_result_has_the_tokens_and_the_cost_of_the_requests(): void
    {
        $result = IngestHelpArticle::make()->handle(HelpArticle::factory()->create(['body' => self::BODY]));

        $this->assertSame(0, $result->tokens);
        $this->assertSame(0.0, $result->cost_usd);
    }

    /**
     * An article with a start and one section, after its first ingestion, and the texts of each request.
     *
     * @return array{HelpArticle, ArrayObject<int, list<string>>}
     */
    private function ingestedArticleWithTwoSections(): array
    {
        $this->app->bind(Chunker::class, fn (): MarkdownChunker => new MarkdownChunker(400));
        /** @var ArrayObject<int, list<string>> $requests */
        $requests = new ArrayObject;
        Embeddings::fake(function (EmbeddingsPrompt $prompt) use ($requests): array {
            $requests[] = array_map(strval(...), array_values($prompt->inputs));

            return array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs);
        });
        $article = HelpArticle::factory()->create(['title' => 'Cancel a trip', 'body' => "You can cancel it.\n\n## The cost\n\nIt costs nothing."]);
        IngestHelpArticle::make()->handle($article);

        return [$article, $requests];
    }

    private function changeBody(HelpArticle $article, string $body): void
    {
        $article->update(['body' => $body, 'content_hash' => HelpArticleFile::hash($article->title, $article->audience, $body)]);
    }
}
