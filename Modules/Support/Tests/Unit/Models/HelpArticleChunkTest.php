<?php

namespace Modules\Support\Tests\Unit\Models;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HelpArticleChunkTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{Channel, list<string>}>
     */
    public static function channels(): array
    {
        return [
            'the user app' => [Channel::UserApp, ['rider', 'all_users']],
            'the driver app' => [Channel::DriverApp, ['driver', 'all_users']],
            'the admin panel' => [Channel::AdminPanel, ['rider', 'driver', 'all_users', 'admin']],
        ];
    }

    /**
     * @param  list<string>  $audiences
     */
    #[Test]
    #[DataProvider('channels')]
    public function a_channel_reads_only_the_chunks_of_its_audiences(Channel $channel, array $audiences): void
    {
        foreach ([HelpArticleAudience::Rider, HelpArticleAudience::Driver, HelpArticleAudience::AllUsers, HelpArticleAudience::Admin] as $audience) {
            HelpArticle::factory()->forAudience($audience)->withChunk(FakeVectors::vector([1, 0]))->create();
        }

        $read = HelpArticleChunk::query()->readableIn($channel)->orderBy('id')->get()->map(fn (HelpArticleChunk $chunk): string => $chunk->audience->value)->all();

        $this->assertSame($audiences, $read);
    }

    /**
     * Each pair of an audience of the chunk and an audience of its article (ADR 0047). The two differ from the import of
     * a new audience to the end of the ingestion.
     *
     * @param  list<string>  $audiences
     */
    #[Test]
    #[DataProvider('channels')]
    public function a_channel_reads_a_chunk_only_when_the_audience_of_the_chunk_and_of_its_article_permit_it(Channel $channel, array $audiences): void
    {
        foreach (HelpArticleAudience::cases() as $ofChunk) {
            foreach (HelpArticleAudience::cases() as $ofArticle) {
                $article = HelpArticle::factory()->forAudience($ofArticle)->create();
                HelpArticleChunk::factory()->for($article, 'article')->create(['audience' => $ofChunk, 'content' => "{$ofChunk->value} {$ofArticle->value}"]);
            }
        }

        $expected = [];

        foreach (HelpArticleAudience::cases() as $ofChunk) {
            foreach (HelpArticleAudience::cases() as $ofArticle) {
                if (in_array($ofChunk->value, $audiences, true) && in_array($ofArticle->value, $audiences, true)) {
                    $expected[] = "{$ofChunk->value} {$ofArticle->value}";
                }
            }
        }

        $this->assertSame($expected, HelpArticleChunk::query()->readableIn($channel)->orderBy('id')->pluck('content')->all());
    }

    #[Test]
    public function a_chunk_has_the_audience_and_the_hash_of_its_article(): void
    {
        $article = HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->withChunk(FakeVectors::vector([1, 0]))->create();
        $chunk = $article->chunks()->firstOrFail();

        $this->assertSame(HelpArticleAudience::Admin, $chunk->audience);
        $this->assertSame($article->content_hash, $chunk->article_hash);
        $this->assertSame($article->body, $chunk->content);
        $this->assertTrue($chunk->article->is($article));
    }

    #[Test]
    public function only_a_chunk_of_the_current_model_is_searchable_and_a_chunk_of_an_old_chunker_stays_until_it_is_replaced(): void
    {
        $article = HelpArticle::factory()->create();
        HelpArticleChunk::factory()->for($article, 'article')->at(0, 'current')->create();
        HelpArticleChunk::factory()->for($article, 'article')->at(1, 'other model')->create(['embedding_model' => 'voyage-3.5']);
        HelpArticleChunk::factory()->for($article, 'article')->at(2, 'other size')->create(['chunker' => 'chunker=markdown max_tokens=1 min_tokens=0']);

        $this->assertSame(['current', 'other size'], HelpArticleChunk::query()->searchable()->orderBy('position')->pluck('content')->all());
    }

    #[Test]
    public function an_article_has_one_chunk_at_each_position(): void
    {
        $article = HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create();

        $this->expectException(UniqueConstraintViolationException::class);

        HelpArticleChunk::factory()->for($article, 'article')->at(0)->create();
    }

    #[Test]
    public function a_deleted_article_deletes_its_chunks(): void
    {
        $article = HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create();
        HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create();

        $article->delete();

        $this->assertSame(1, HelpArticleChunk::query()->count());
    }

    #[Test]
    public function postgresql_calculates_the_words_of_a_chunk_from_its_heading_and_its_content_and_again_after_a_change(): void
    {
        $chunk = HelpArticleChunk::factory()->create(['heading' => 'Unpaid trips', 'content' => 'Tap Pay.']);

        $this->assertSame("'pay':4 'tap':3 'trip':2B 'unpaid':1B", $chunk->refresh()->search_vector);

        $chunk->update(['heading' => null, 'content' => 'Select a card.']);

        $this->assertSame("'card':3 'select':1", $chunk->refresh()->search_vector);
        $this->assertArrayNotHasKey('search_vector', $chunk->toArray());
    }

    #[Test]
    public function the_vector_is_not_in_the_array_form_of_a_chunk(): void
    {
        $chunk = HelpArticleChunk::factory()->create();

        $this->assertArrayNotHasKey('embedding', $chunk->toArray());
        $this->assertArrayHasKey('embedding_model', $chunk->toArray());
    }
}
