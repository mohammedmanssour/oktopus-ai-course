<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\EmbedHelpArticles;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\Models\HelpArticle;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmbedHelpArticlesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<list<string>> the inputs of each embedding request, in sequence */
    private array $requests = [];

    #[Test]
    public function only_the_articles_with_no_current_embedding_are_sent(): void
    {
        $vector = FakeVectors::vector([1, 0]);
        HelpArticle::factory()->withEmbedding($vector)->create(['title' => 'Current']);
        HelpArticle::factory()->create(['title' => 'New']);
        HelpArticle::factory()->withEmbedding($vector)->create(['title' => 'Other model', 'embedding_model' => 'voyage-3.5']);
        $this->fakeVectors();

        $result = EmbedHelpArticles::make()->handle();

        $this->assertSame([[$this->text('New'), $this->text('Other model')]], $this->requests);
        $this->assertCount(2, $result->embedded);
        $this->assertSame(1, $result->requests);
    }

    #[Test]
    public function the_request_embeds_documents(): void
    {
        HelpArticle::factory()->create();
        $this->fakeVectors();

        EmbedHelpArticles::make()->handle();

        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->providerOptions['input_type'] === 'document');
    }

    #[Test]
    public function each_vector_is_stored_with_the_model_and_the_hash_of_its_text(): void
    {
        $this->freezeSecond();
        $article = HelpArticle::factory()->create(['title' => 'Settle an unpaid trip']);
        $this->fakeVectors();

        $result = EmbedHelpArticles::make()->handle();

        $article->refresh();
        $this->assertSame([$article->slug], $result->embedded);
        $this->assertTrue($article->hasCurrentEmbedding());
        $this->assertSame('voyage-4', $article->embedding_model);
        $this->assertSame($article->content_hash, $article->embedded_hash);
        $this->assertTrue($article->embedded_at?->equalTo(now()));
        $this->assertEqualsWithDelta(FakeVectors::vector([1, 0]), $article->embedding, 1e-7);
    }

    #[Test]
    public function a_second_run_makes_no_request(): void
    {
        HelpArticle::factory()->count(3)->create();
        $this->fakeVectors();
        EmbedHelpArticles::make()->handle();

        $result = EmbedHelpArticles::make()->handle();

        $this->assertCount(1, $this->requests);
        $this->assertSame(0, $result->requests);
        $this->assertSame([], $result->embedded);
    }

    #[Test]
    public function all_embeds_each_article_again(): void
    {
        HelpArticle::factory()->withEmbedding(FakeVectors::vector([0, 1]))->count(2)->create();
        $this->fakeVectors();

        $result = EmbedHelpArticles::make()->handle(all: true);

        $this->assertCount(2, $result->embedded);
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function the_articles_are_sent_in_batches_of_twenty(): void
    {
        HelpArticle::factory()->count(45)->sequence(fn ($sequence) => ['title' => "Article {$sequence->index}"])->create();
        $this->fakeVectors();

        $result = EmbedHelpArticles::make()->handle();

        $this->assertSame([20, 20, 5], array_map(count(...), $this->requests));
        $this->assertSame(3, $result->requests);
        $this->assertSame(45, HelpArticle::query()->searchable()->count());
    }

    #[Test]
    public function a_batch_stays_below_the_tokens_of_one_request(): void
    {
        config(['ai.providers.voyageai.models.embeddings.max_request_tokens' => 1_000]);
        // Each text can have 445 tokens: 345 bytes and the instruction. Two fit in 1,000, three do not.
        HelpArticle::factory()->count(5)->sequence(fn ($sequence) => ['title' => "Article {$sequence->index}", 'body' => str_repeat('a', 334)])->create();
        $this->fakeVectors();

        EmbedHelpArticles::make()->handle();

        $this->assertSame([2, 2, 1], array_map(count(...), $this->requests));
    }

    #[Test]
    public function the_tokens_and_the_cost_of_all_requests_are_added(): void
    {
        HelpArticle::factory()->count(25)->sequence(fn ($sequence) => ['title' => "Article {$sequence->index}"])->create();
        $this->fakeVectors();

        $result = EmbedHelpArticles::make()->handle();

        // The fake counts 100 tokens for each text: 2,000 and 500. 2,500 tokens at $0.06 for one million.
        $this->assertSame(2, $result->requests);
        $this->assertSame(2_500, $result->tokens);
        $this->assertEqualsWithDelta(0.00015, $result->cost_usd, 1e-12);
    }

    #[Test]
    public function an_article_that_changes_during_the_request_gets_no_vector(): void
    {
        $article = HelpArticle::factory()->create();
        $this->fakeVectors(function () use ($article): void {
            // The import writes a new text while the request is on its way.
            HelpArticle::query()->whereKey($article->id)->update([
                'body' => 'A new body.',
                'content_hash' => HelpArticleFile::hash($article->title, $article->audience, 'A new body.'),
            ]);
        });

        $result = EmbedHelpArticles::make()->handle();

        $this->assertSame([$article->slug], $result->changed);
        $this->assertSame([], $result->embedded);
        $this->assertNull($article->refresh()->embedding);
        $this->assertFalse($article->hasCurrentEmbedding());
    }

    #[Test]
    public function a_provider_error_keeps_the_vectors_of_the_earlier_batches_and_stores_nothing_for_its_batch(): void
    {
        HelpArticle::factory()->count(25)->sequence(fn ($sequence) => ['title' => "Article {$sequence->index}"])->create();
        $this->fakeVectors(function (): void {
            if (count($this->requests) === 2) {
                throw new AiException('The provider failed.');
            }
        });

        try {
            EmbedHelpArticles::make()->handle();
            $this->fail('The provider error was not thrown.');
        } catch (AiProviderUnavailableException) {
            // The job lets the queue try again.
        }

        $this->assertSame(20, HelpArticle::query()->searchable()->count());
        $this->assertSame(5, HelpArticle::query()->withoutCurrentEmbedding()->count());
    }

    #[Test]
    public function an_article_above_the_maximum_input_is_not_sent_and_the_others_are(): void
    {
        config(['ai.providers.voyageai.models.embeddings.max_text_tokens' => 500]);
        HelpArticle::factory()->create(['slug' => 'short', 'title' => 'Short']);
        HelpArticle::factory()->create(['slug' => 'long', 'title' => 'Long', 'body' => str_repeat('a', 401)]);
        $this->fakeVectors();

        $result = EmbedHelpArticles::make()->handle();

        $this->assertSame(['long'], $result->too_long);
        $this->assertSame(['short'], $result->embedded);
        $this->assertSame([[$this->text('Short')]], $this->requests);
        $this->assertSame(['long'], HelpArticle::query()->withoutCurrentEmbedding()->pluck('slug')->all());
    }

    #[Test]
    public function no_article_makes_no_request(): void
    {
        $this->fakeVectors();

        $result = EmbedHelpArticles::make()->handle();

        $this->assertSame(0, $result->requests);
        Embeddings::assertNothingGenerated();
    }

    /**
     * Fakes the embeddings: each text gets the same vector and 100 tokens, and each request is recorded. The
     * callback runs during the request, before the vectors return.
     */
    private function fakeVectors(?callable $during = null): void
    {
        Embeddings::fake(function (EmbeddingsPrompt $prompt) use ($during): EmbeddingsResponse {
            $this->requests[] = array_values($prompt->inputs);

            if ($during !== null) {
                $during();
            }

            return new EmbeddingsResponse(
                array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs),
                new Usage(100 * count($prompt->inputs)),
                new Meta('voyageai', 'voyage-4'),
            );
        });
    }

    private function text(string $title): string
    {
        return $title."\n\nOpen the trip in the app, and pay the amount that it shows.";
    }
}
