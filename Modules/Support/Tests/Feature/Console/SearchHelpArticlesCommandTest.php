<?php

namespace Modules\Support\Tests\Feature\Console;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Tests\Support\FakeScores;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SearchHelpArticlesCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.search.min_similarity' => 0.5]);
        FakeVectors::fake(['how do i pay it?' => [1, 0]]);

        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->withChunk(FakeVectors::vector([1, 0.2]))->create(['slug' => 'pay-an-unpaid-trip']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->withChunk(FakeVectors::vector([1, 0]))->create(['slug' => 'unpaid-trip-policy']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->withChunk(FakeVectors::vector([1, 2]))->create(['slug' => 'request-a-trip']);
    }

    #[Test]
    public function it_prints_the_normalized_question_the_values_of_the_search_and_each_result_with_its_similarity(): void
    {
        $this->search('How do I pay it?')
            ->expectsOutput('Question: how do i pay it?')
            ->expectsOutput('App: user-app. Minimum similarity: 0.50. Limit: 5.')
            ->expectsOutputToContain('| 1 | 0.981      | pay-an-unpaid-trip | rider    |')
            ->doesntExpectOutputToContain('unpaid-trip-policy')
            ->doesntExpectOutputToContain('request-a-trip')
            ->expectsOutputToContain('Tokens: 0. Cost: $0.00000000. Time:')
            ->assertSuccessful();
    }

    #[Test]
    public function the_admin_app_finds_the_admin_policy_and_min_shows_the_articles_below_the_minimum(): void
    {
        $this->search('How do I pay it?', ['--app' => 'admin', '--min' => '0'])
            ->expectsOutput('App: admin-panel. Minimum similarity: 0.00. Limit: 5.')
            ->expectsOutputToContain('| 1 | 1.000      | unpaid-trip-policy | admin    |')
            ->expectsOutputToContain('| 2 | 0.981      | pay-an-unpaid-trip | rider    |')
            ->expectsOutputToContain('| 3 | 0.447      | request-a-trip     | rider    |')
            ->assertSuccessful();
    }

    #[Test]
    public function with_the_reranker_each_result_has_its_score_and_min_turns_the_reranker_off(): void
    {
        config(['support.articles.rerank.enabled' => true]);
        HelpArticle::query()->where('slug', 'pay-an-unpaid-trip')->update(['title' => 'Unpaid']);
        HelpArticle::query()->where('slug', 'request-a-trip')->update(['title' => 'Request']);
        FakeScores::fake(['Unpaid' => 0.6, 'Request' => 0.9]);

        $this->search('How do I pay it?')
            ->expectsOutput('Reranked with rerank-3. Minimum score: 0.50. The minimum similarity was not used.')
            ->expectsOutputToContain('| 1 | 0.900 | 0.447      | request-a-trip     | rider    |')
            ->expectsOutputToContain('| 2 | 0.600 | 0.981      | pay-an-unpaid-trip | rider    |')
            ->expectsOutputToContain('Reranking tokens:')
            ->assertSuccessful();

        $this->search('How do I pay it?', ['--min' => '0'])
            ->doesntExpectOutputToContain('Reranked')
            ->expectsOutputToContain('| 1 | 0.981      | pay-an-unpaid-trip | rider    |')
            ->assertSuccessful();
    }

    #[Test]
    public function the_limit_is_used(): void
    {
        $this->search('How do I pay it?', ['--app' => 'admin', '--limit' => '1'])
            ->expectsOutput('App: admin-panel. Minimum similarity: 0.50. Limit: 1.')
            ->doesntExpectOutputToContain('pay-an-unpaid-trip')
            ->assertSuccessful();
    }

    #[Test]
    public function with_no_article_near_enough_it_says_so(): void
    {
        FakeVectors::fake(['write me a poem.' => [0, 0, 1]]);

        $this->search('Write me a poem.')
            ->expectsOutput('No help article is at or above the minimum similarity.')
            ->assertSuccessful();
    }

    #[Test]
    public function an_unknown_app_is_refused(): void
    {
        $this->search('How do I pay it?', ['--app' => 'rider'])
            ->expectsOutput('The app must be one of: user, driver, admin.')
            ->assertExitCode(2);
    }

    #[Test]
    public function an_ai_provider_that_fails_gives_the_error_and_the_text_of_the_provider(): void
    {
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28: Operation timed out after 5001 milliseconds')));

        $this->search('A question with no word of an article: zebra')
            ->expectsOutput('The search of help articles is unavailable. Try again later. cURL error 28: Operation timed out after 5001 milliseconds')
            ->assertFailed();
    }

    #[Test]
    public function an_answer_of_the_keyword_search_has_a_warning_and_no_similarity(): void
    {
        HelpArticle::factory()->withChunk(FakeVectors::vector([0, 1]))->create(['slug' => 'report-a-safety-problem', 'body' => 'Tap Pay to settle the trip.']);
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderTimeoutException(new Exception('cURL error 28')));

        $this->search('Settle the trip')
            ->expectsOutput('The embedding provider failed. These articles have a word of the question. The minimum similarity was not used.')
            ->expectsOutputToContain('report-a-safety-problem')
            ->assertSuccessful();
    }

    /**
     * @param  array<string, string>  $options
     */
    private function search(string $question, array $options = []): PendingCommand
    {
        $command = $this->artisan('support:articles:search', ['question' => $question, ...$options]);
        assert($command instanceof PendingCommand);

        return $command;
    }
}
