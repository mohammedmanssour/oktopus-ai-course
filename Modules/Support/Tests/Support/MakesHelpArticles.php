<?php

namespace Modules\Support\Tests\Support;

use Illuminate\Support\Str;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;

/**
 * Help articles for a test of a prompt or of a question.
 */
trait MakesHelpArticles
{
    /**
     * Retrieved chunks that no search made and that are in no table: each one is the one chunk of an article, by the
     * slug of the article.
     *
     * @param  array<string, string>  $bodies  by slug
     */
    protected function retrieved(array $bodies = ['pay-an-unpaid-trip' => 'Open the trip in the app, and tap Pay.'], int $notFit = 0): RetrievedHelpArticlesData
    {
        $chunks = [];

        foreach ($bodies as $slug => $body) {
            $chunks[] = $this->foundChunk($slug, $body, similarity: 0.3961 - 0.01 * count($chunks));
        }

        return RetrievedHelpArticlesData::fromArray(['chunks' => $chunks, 'not_fit' => $notFit, 'status' => RetrievalStatus::Completed]);
    }

    /**
     * One found chunk that is in no table, with its article. Two chunks of one article need the same article id.
     */
    protected function foundChunk(string $slug, string $content, int $position = 0, ?float $similarity = 0.5, string $title = 'Settle an unpaid trip', ?int $articleId = null, ?string $heading = null, int $section = 0): FoundHelpArticleChunkData
    {
        $articleId ??= crc32($slug);
        $article = HelpArticle::factory()->make(['slug' => $slug, 'title' => $title, 'body' => $content])->forceFill(['id' => $articleId]);
        $chunk = (new HelpArticleChunk)->forceFill(['help_article_id' => $articleId, 'position' => $position, 'content' => $content, 'audience' => $article->audience, 'heading' => $heading, 'anchor' => $heading === null ? null : Str::slug($heading), 'section_position' => $section]);

        return FoundHelpArticleChunkData::fromArray(['chunk' => $chunk->setRelation('article', $article), 'similarity' => $similarity]);
    }

    /**
     * Turns the retrieval on for one text: the table gets one article that the audience can read, with one searchable
     * chunk, and the text gets a vector near the vector of the chunk. TestCase turns the retrieval off for each other test.
     * Each other text gets a vector that is far from the chunk: its block has no article.
     *
     * @param  list<string>  $otherTexts
     */
    protected function withRetrievalFor(string $text, string $slug = 'pay-an-unpaid-trip', HelpArticleAudience $audience = HelpArticleAudience::AllUsers, array $otherTexts = []): HelpArticle
    {
        config(['support.articles.context.limit' => 5, 'support.articles.search.min_similarity' => 0.5]);
        FakeVectors::fake([
            SearchHelpArticles::normalize($text) => [1, 0],
            ...array_fill_keys(array_map(SearchHelpArticles::normalize(...), $otherTexts), [0, 1]),
        ]);

        return HelpArticle::factory()->forAudience($audience)->withChunk(FakeVectors::vector([1, 0.2]))->create([
            'slug' => $slug,
            'title' => 'Settle an unpaid trip',
            'body' => 'Open the trip in the app, and tap Pay.',
        ]);
    }
}
