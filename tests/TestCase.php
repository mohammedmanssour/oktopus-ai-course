<?php

namespace Tests;

use Database\Seeders\InstallSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\Attributes\Seeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Reranking;
use Modules\Shared\Support\Money;
use Modules\Support\Agents\ConversationSummaryAgent;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use Modules\Support\Agents\SearchQuestionAgent;
use Modules\Support\Agents\SubQuestionAgent;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Agents\SupportRequestTriageAgent;

#[Seeder(InstallSeeder::class)]
abstract class TestCase extends BaseTestCase
{
    /**
     * The agents of Oktopus. setUp() gives each one a fake that refuses a prompt without a response, so no
     * test reaches the AI provider by mistake, and a test that forgets the fake fails with the prompt in its
     * error. A test that needs an answer calls fake([...]) on the agent again; that call replaces this one.
     * AgentsAreFakedInTestsTest fails when an agent is not in this list.
     *
     * @var list<class-string<Agent>>
     */
    public const array Agents = [
        SupportAgent::class,
        SupportRequestTriageAgent::class,
        ConversationSummaryAgent::class,
        SearchQuestionAgent::class,
        SubQuestionAgent::class,
        HypotheticalAnswerAgent::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->preventStrayPrompts();
        $this->preventStrayEmbeddings();
        $this->preventStrayRerankings();
        $this->withoutHelpArticleRetrieval();
        $this->withoutReranking();
    }

    /**
     * Gives each agent a fake with no response, which refuses each prompt.
     */
    protected function preventStrayPrompts(): void
    {
        foreach (self::Agents as $agent) {
            $agent::fake()->preventStrayPrompts();
        }
    }

    /**
     * Gives the embeddings a fake with no response, which refuses each request. The default fake of the SDK returns
     * random vectors: a test that forgets its fake would pass or fail by chance. A test that needs vectors calls
     * FakeVectors::fake() or Embeddings::fake() again; that call replaces this one.
     */
    protected function preventStrayEmbeddings(): void
    {
        Embeddings::fake()->preventStrayEmbeddings();
    }

    /**
     * Gives the reranker a fake with no response, which refuses each request. The default fake of the SDK returns a random
     * order: a test that forgets its fake would pass or fail by chance.
     */
    protected function preventStrayRerankings(): void
    {
        Reranking::fake()->preventStrayRerankings();
    }

    /**
     * Turns the reranker of the help articles off (`support.articles.rerank.enabled`). A test of the search decides its order
     * with the vectors. A test of the reranker turns it on and gives the scores with Reranking::fake().
     */
    protected function withoutReranking(): void
    {
        config(['support.articles.rerank.enabled' => false]);
    }

    /**
     * Turns the retrieval of help articles off (`support.articles.context.limit` 0). Each question and each draft
     * answer retrieves help articles before its prompt (RetrieveHelpArticles), and a test of a question is not a
     * test of the search: without this, each such test needs vectors. A test of the retrieval sets the limit again
     * and gives its vectors with FakeVectors::fake().
     */
    protected function withoutHelpArticleRetrieval(): void
    {
        config(['support.articles.context.limit' => 0]);
    }

    /**
     * little help to dump DB queries
     */
    protected function dumpQueries()
    {
        DB::listen(fn ($q) => dump($q));
    }

    public function assertModelIs(Model $expected, Model $given)
    {
        $this->assertTrue(
            $given->is($expected),
            'The expected model is not the same as the given model'
        );
    }

    public function assertModelIsNot(Model $expected, Model $given)
    {
        $this->assertFalse(
            $given->is($expected),
            'The expected model is the same as the given model'
        );
    }

    public function assertPriceEquals(Money|float $expected, Money $given)
    {
        if (is_numeric($expected)) {
            $expected = Money::fromDecimal($expected);
        }
        $this->assertTrue($expected->equals($given), 'The expected price is not equal to the given price.');
    }
}
