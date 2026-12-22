<?php

namespace Modules\Support\Tests\Unit\Models;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\Models\HelpArticle;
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
    public function the_text_to_embed_is_the_title_and_the_body(): void
    {
        $article = HelpArticle::factory()->make(['title' => 'Settle an unpaid trip', 'body' => 'Open the trip in the app.']);

        $this->assertSame("Settle an unpaid trip\n\nOpen the trip in the app.", $article->textToEmbed());
    }

    #[Test]
    public function a_new_article_has_no_current_embedding(): void
    {
        $article = HelpArticle::factory()->create();

        $this->assertNull($article->refresh()->embedding);
        $this->assertFalse($article->hasCurrentEmbedding());
    }

    #[Test]
    public function an_article_with_a_vector_of_its_text_and_of_the_model_has_a_current_embedding(): void
    {
        $vector = FakeVectors::vector([1, 0]);
        $article = HelpArticle::factory()->withEmbedding($vector)->create()->refresh();

        $this->assertTrue($article->hasCurrentEmbedding());
        $this->assertSame('voyage-4', $article->embedding_model);
        $this->assertSame($article->content_hash, $article->embedded_hash);
        $this->assertEqualsWithDelta($vector, $article->embedding, 1e-6);
    }

    #[Test]
    public function an_article_whose_text_changed_after_its_vector_has_no_current_embedding(): void
    {
        $article = HelpArticle::factory()->withEmbedding(FakeVectors::vector([1, 0]))->create();

        $article->update([
            'body' => 'Open the trip, and select a card.',
            'content_hash' => HelpArticleFile::hash($article->title, $article->audience, 'Open the trip, and select a card.'),
        ]);

        $this->assertFalse($article->refresh()->hasCurrentEmbedding());
    }

    #[Test]
    public function an_article_with_a_vector_of_a_different_model_has_no_current_embedding(): void
    {
        $article = HelpArticle::factory()->withEmbedding(FakeVectors::vector([1, 0]))->create(['embedding_model' => 'voyage-3.5']);

        $this->assertFalse($article->refresh()->hasCurrentEmbedding());
    }

    #[Test]
    public function the_two_scopes_divide_the_articles_by_the_rule_of_has_current_embedding(): void
    {
        $vector = FakeVectors::vector([1, 0]);
        HelpArticle::factory()->withEmbedding($vector)->create(['slug' => 'current']);
        HelpArticle::factory()->create(['slug' => 'no-vector']);
        HelpArticle::factory()->withEmbedding($vector)->create(['slug' => 'other-model', 'embedding_model' => 'voyage-3.5']);
        HelpArticle::factory()->withEmbedding($vector)->create(['slug' => 'old-text', 'embedded_hash' => str_repeat('0', 64)]);

        $searchable = HelpArticle::query()->searchable()->orderBy('slug')->pluck('slug')->all();
        $without = HelpArticle::query()->withoutCurrentEmbedding()->orderBy('slug')->pluck('slug')->all();
        $byModel = HelpArticle::query()->orderBy('slug')->get()->filter(fn (HelpArticle $article): bool => $article->hasCurrentEmbedding())->pluck('slug')->all();

        $this->assertSame(['current'], $searchable);
        $this->assertSame(['no-vector', 'old-text', 'other-model'], $without);
        $this->assertSame($searchable, array_values($byModel));
    }

    #[Test]
    public function the_vector_is_not_in_the_array_form_of_an_article(): void
    {
        $article = HelpArticle::factory()->withEmbedding(FakeVectors::vector([1, 0]))->create();

        $this->assertArrayNotHasKey('embedding', $article->toArray());
        $this->assertArrayHasKey('embedding_model', $article->toArray());
    }

    private function oneArticleForEachAudience(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'for-riders']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Driver)->create(['slug' => 'for-drivers']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::AllUsers)->create(['slug' => 'for-all-users']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(['slug' => 'for-admins']);
    }
}
