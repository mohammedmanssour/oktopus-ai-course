<?php

namespace Modules\Support\Tests\Unit\Models;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HelpArticleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{Channel, list<string>}>
     */
    public static function channels(): array
    {
        return [
            'the user app' => [Channel::UserApp, ['for-riders', 'for-all-users']],
            'the driver app' => [Channel::DriverApp, ['for-drivers', 'for-all-users']],
            'the admin panel' => [Channel::AdminPanel, ['for-riders', 'for-drivers', 'for-all-users', 'for-admins']],
        ];
    }

    /**
     * @param  list<string>  $slugs
     */
    #[Test]
    #[DataProvider('channels')]
    public function a_channel_reads_only_the_articles_of_its_audiences(Channel $channel, array $slugs): void
    {
        $this->oneArticleForEachAudience();

        $read = HelpArticle::query()->readableIn($channel)->orderBy('id')->pluck('slug')->all();

        $this->assertSame($slugs, $read);
    }

    #[Test]
    public function no_app_of_a_rider_or_a_driver_reads_an_admin_policy(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->count(3)->create();

        $this->assertSame(0, HelpArticle::query()->readableIn(Channel::UserApp)->count());
        $this->assertSame(0, HelpArticle::query()->readableIn(Channel::DriverApp)->count());
    }

    #[Test]
    public function two_articles_cannot_have_one_slug(): void
    {
        HelpArticle::factory()->create(['slug' => 'pay-an-unpaid-trip']);

        $this->expectException(UniqueConstraintViolationException::class);

        HelpArticle::factory()->create(['slug' => 'pay-an-unpaid-trip']);
    }

    #[Test]
    public function the_chunks_of_an_article_are_in_the_sequence_of_their_positions(): void
    {
        $article = HelpArticle::factory()->create();
        HelpArticleChunk::factory()->for($article, 'article')->at(1, 'second')->create();
        HelpArticleChunk::factory()->for($article, 'article')->at(0, 'first')->create();

        $this->assertSame(['first', 'second'], $article->chunks->pluck('content')->all());
    }

    #[Test]
    public function the_two_scopes_divide_the_articles_by_their_current_chunks(): void
    {
        $vector = FakeVectors::vector([1, 0]);
        HelpArticle::factory()->withChunk($vector)->create(['slug' => 'current']);
        HelpArticle::factory()->create(['slug' => 'no-chunk']);
        $otherModel = HelpArticle::factory()->withChunk($vector)->create(['slug' => 'other-model']);
        $oldText = HelpArticle::factory()->withChunk($vector)->create(['slug' => 'old-text']);

        $otherSize = HelpArticle::factory()->withChunk($vector)->create(['slug' => 'other-size']);

        $otherSize->chunks()->update(['chunker' => 'chunker=markdown max_tokens=1 min_tokens=0']);
        $otherModel->chunks()->update(['embedding_model' => 'voyage-3.5']);
        $oldText->update(['content_hash' => HelpArticleFile::hash($oldText->title, $oldText->audience, 'A new body.'), 'body' => 'A new body.']);

        $this->assertSame(['current'], HelpArticle::query()->withCurrentChunks()->orderBy('slug')->pluck('slug')->all());
        $this->assertSame(['no-chunk', 'old-text', 'other-model', 'other-size'], HelpArticle::query()->withoutCurrentChunks()->orderBy('slug')->pluck('slug')->all());
    }

    #[Test]
    public function one_chunk_of_the_current_text_makes_the_chunks_of_an_article_current(): void
    {
        $article = HelpArticle::factory()->withChunk(FakeVectors::vector([1, 0]))->create();
        HelpArticleChunk::factory()->for($article, 'article')->at(1)->create(['article_hash' => str_repeat('0', 64)]);

        $this->assertSame(1, HelpArticle::query()->withCurrentChunks()->count());
    }

    private function oneArticleForEachAudience(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'for-riders']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Driver)->create(['slug' => 'for-drivers']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::AllUsers)->create(['slug' => 'for-all-users']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(['slug' => 'for-admins']);
    }
}
