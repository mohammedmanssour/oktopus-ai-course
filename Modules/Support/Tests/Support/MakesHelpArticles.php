<?php

namespace Modules\Support\Tests\Support;

use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Data\FoundHelpArticleData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Models\HelpArticle;

/**
 * Help articles for a test of a prompt or of a question.
 */
trait MakesHelpArticles
{
    /**
     * Retrieved articles that no search made and that are in no table: each one is a slug with its body.
     *
     * @param  array<string, string>  $bodies  by slug
     */
    protected function retrieved(array $bodies = ['pay-an-unpaid-trip' => 'Open the trip in the app, and tap Pay.'], int $notFit = 0): RetrievedHelpArticlesData
    {
        $articles = [];

        foreach ($bodies as $slug => $body) {
            $articles[] = FoundHelpArticleData::fromArray([
                'article' => HelpArticle::factory()->make(['slug' => $slug, 'title' => 'Settle an unpaid trip', 'body' => $body]),
                'similarity' => 0.3961 - 0.01 * count($articles),
            ]);
        }

        return RetrievedHelpArticlesData::fromArray(['articles' => $articles, 'not_fit' => $notFit, 'status' => RetrievalStatus::Completed]);
    }

    /**
     * Turns the retrieval on for one text: the table gets one searchable article that the audience can read, and
     * the text gets a vector near the vector of the article. TestCase turns the retrieval off for each other test.
     */
    protected function withRetrievalFor(string $text, string $slug = 'pay-an-unpaid-trip', HelpArticleAudience $audience = HelpArticleAudience::AllUsers): HelpArticle
    {
        config(['support.articles.context.limit' => 3, 'support.articles.search.min_similarity' => 0.5]);
        FakeVectors::fake([SearchHelpArticles::normalize($text) => [1, 0]]);

        return HelpArticle::factory()->forAudience($audience)->withEmbedding(FakeVectors::vector([1, 0.2]))->create([
            'slug' => $slug,
            'title' => 'Settle an unpaid trip',
            'body' => 'Open the trip in the app, and tap Pay.',
        ]);
    }
}
