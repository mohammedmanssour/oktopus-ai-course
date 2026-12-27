<?php

namespace Modules\Support\Tests\Unit\Evals;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\IngestHelpArticle;
use Modules\Support\Actions\SearchHelpArticleChunks;
use Modules\Support\Actions\SearchHelpArticleChunksByKeyword;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Evals\SearchChunksInMemory;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\Models\HelpArticle;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * A measurement is only useful when its search is the search of the assistant. So each test compares the index in
 * memory with the table, on the same articles and the same vectors.
 */
class SearchChunksInMemoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.chunks.max_tokens' => 400, 'support.articles.chunks.min_tokens' => 0]);
        FakeVectors::fake([
            'do i pay a fee?' => [1, 0],
            "Cancel a trip\n\nYou can cancel it." => [1, 1],
            "Cancel a trip > The cost\n\n## The cost\n\nIt costs nothing." => [1, 0.2],
            "Refund policy\n\nApprove a refund." => [1, 0.1],
            "Drive\n\nDrive a car." => [1, 0.5],
            "Sign in\n\nUse your email address." => [0, 1],
        ]);

        foreach ([
            ['cancel-a-trip', 'Cancel a trip', HelpArticleAudience::Rider, "You can cancel it.\n\n## The cost\n\nIt costs nothing."],
            ['refund-policy', 'Refund policy', HelpArticleAudience::Admin, 'Approve a refund.'],
            ['drive', 'Drive', HelpArticleAudience::Driver, 'Drive a car.'],
            ['sign-in', 'Sign in', HelpArticleAudience::AllUsers, 'Use your email address.'],
        ] as [$slug, $title, $audience, $body]) {
            IngestHelpArticle::make()->handle(HelpArticle::factory()->forAudience($audience)->create(['slug' => $slug, 'title' => $title, 'body' => $body]));
        }
    }

    /**
     * @param  list<string>  $expected
     */
    #[Test]
    #[TestWith([Channel::UserApp, 0.5, 10, ['cancel-a-trip#1', 'cancel-a-trip#0']])]
    #[TestWith([Channel::UserApp, 0.0, 10, ['cancel-a-trip#1', 'cancel-a-trip#0', 'sign-in#0']])]
    #[TestWith([Channel::DriverApp, 0.5, 10, ['drive#0']])]
    #[TestWith([Channel::AdminPanel, 0.5, 2, ['refund-policy#0', 'cancel-a-trip#1']])]
    public function it_finds_the_same_chunks_as_the_table_for_each_app(Channel $channel, float $minimum, int $limit, array $expected): void
    {
        $inTable = $this->search(SearchHelpArticleChunks::make(), $channel, $minimum, $limit);
        $inMemory = $this->search(SearchChunksInMemory::of(app(Chunker::class)), $channel, $minimum, $limit);

        $this->assertSame($expected, array_keys($inTable));
        $this->assertSame($expected, array_keys($inMemory));
        $this->assertEqualsWithDelta($inTable, $inMemory, 1e-6);
    }

    /**
     * A merge would read the chunks of the table, which have a different size.
     */
    #[Test]
    public function it_is_a_vector_search_in_a_hybrid_mode_too(): void
    {
        config(['support.articles.search.mode' => 'hybrid_all']);
        SearchHelpArticleChunksByKeyword::mock()->shouldNotReceive('handle');

        $found = $this->search(SearchChunksInMemory::of(app(Chunker::class)), Channel::UserApp, 0.5, 10);

        $this->assertSame(['cancel-a-trip#1', 'cancel-a-trip#0'], array_keys($found));
    }

    /**
     * @return array<string, float> the similarity, by the slug and the position
     */
    private function search(SearchHelpArticleChunks $search, Channel $channel, float $minimum, int $limit): array
    {
        $found = $search->handle($channel, HelpArticleSearchData::fromArray(['question' => 'Do I pay a fee?', 'limit' => $limit, 'min_similarity' => $minimum]));

        return array_combine(
            array_map(fn (FoundHelpArticleChunkData $chunk): string => $chunk->chunk->article->slug.'#'.$chunk->chunk->position, $found->chunks),
            array_map(fn (FoundHelpArticleChunkData $chunk): float => $chunk->similarity, $found->chunks),
        );
    }
}
