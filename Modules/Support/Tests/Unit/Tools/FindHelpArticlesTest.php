<?php

namespace Modules\Support\Tests\Unit\Tools;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Embeddings;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\SimilaritySearch;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Evals\AnswersEval;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Support\Tools\FindHelpArticles;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The search tool of the help articles (ADR 0042). The vectors are fixed directions (FakeVectors): the query has the
 * direction [1, 0], so a chunk with [1, 0.1] is nearer than a chunk with [1, 0.5]. Each article of a test has one
 * chunk, when the test does not add more.
 */
class FindHelpArticlesTest extends TestCase
{
    use RefreshDatabase;

    private const string QUERY = 'My driver cancelled the trip. Do I pay?';

    private const string NORMALIZED = 'my driver cancelled the trip. do i pay?';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'support.articles.tool.limit' => 4,
            'support.articles.tool.max_searches' => 2,
            'support.articles.context.max_tokens' => 1500,
            'support.articles.turn.max_chunks' => 8,
            'support.articles.turn.max_tokens' => 2500,
            'support.articles.search.min_similarity' => 0.5,
        ]);
        FakeVectors::fake([self::NORMALIZED => [1, 0], 'a second query about the trip' => [1, 0], 'a third query about the trip' => [1, 0]]);
    }

    #[Test]
    public function it_is_the_similarity_search_tool_of_the_sdk_with_its_own_name(): void
    {
        $tool = new FindHelpArticles(Channel::UserApp, TurnChunks::none());

        $this->assertInstanceOf(SimilaritySearch::class, $tool);
        $this->assertSame('FindHelpArticles', ToolNameResolver::resolve($tool));
        $this->assertSame(AnswersEval::SearchTool, ToolNameResolver::resolve($tool));
    }

    #[Test]
    public function its_description_says_when_to_search_and_how_many_times(): void
    {
        config(['support.articles.tool.max_searches' => 3]);
        $description = (new FindHelpArticles(Channel::UserApp, TurnChunks::none()))->description();

        $this->assertStringContainsString('Code already searched with the words of the newest message', $description);
        $this->assertStringContainsString('Call this tool when a tool result gave you the subject of the message, and the block does not give the rule for that subject.', $description);
        $this->assertStringContainsString('You can search 3 times for one message.', $description);
    }

    /**
     * The description and the instructions say the same thing about the search of code. With the mode `tool`, there is none.
     */
    #[Test]
    public function with_the_mode_tool_its_description_and_its_argument_name_no_block_and_no_earlier_search(): void
    {
        config(['support.articles.mode' => 'tool']);
        $tool = new FindHelpArticles(Channel::UserApp, TurnChunks::none());
        $schema = (new ObjectSchema($tool->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertStringContainsString('Code did not search for the newest message.', $tool->description());
        $this->assertStringContainsString('Call this tool before you answer when the answer needs a rule of Oktopus', $tool->description());
        $this->assertStringNotContainsString('already searched', $tool->description());
        $this->assertStringNotContainsString('tool result', (string) json_encode($schema));
    }

    /**
     * The description is a part of the cached start of each request (ADR 0025), and the driver app has the tool too.
     * So it names no tool of one app.
     */
    #[Test]
    public function its_description_is_the_same_text_in_each_app_and_names_no_tool_of_one_app(): void
    {
        $rider = (new FindHelpArticles(Channel::UserApp, TurnChunks::none()))->description();
        $driver = (new FindHelpArticles(Channel::DriverApp, TurnChunks::none()))->description();

        $this->assertSame($rider, $driver);

        foreach (['LookupTrip', 'ListTrips', 'LookupPayments', 'LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus'] as $tool) {
            $this->assertStringNotContainsString($tool, $rider);
        }
    }

    /**
     * The model writes the query and nothing else. The audience is not an argument, so the model cannot select it.
     */
    #[Test]
    public function its_schema_has_one_required_string_the_query(): void
    {
        $schema = (new ObjectSchema((new FindHelpArticles(Channel::UserApp, TurnChunks::none()))->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame(['query'], array_keys($schema['properties']));
        $this->assertSame('string', $schema['properties']['query']['type']);
        $this->assertSame(['query'], $schema['required']);
    }

    #[Test]
    public function a_rider_never_gets_a_chunk_of_an_admin_policy_also_when_it_is_the_nearest_chunk(): void
    {
        $this->article('refund-policy', [1, 0], 'An admin refunds the reserved amount.', HelpArticleAudience::Admin);
        $this->article('when-the-driver-cancels', [1, 0.2], 'The cancellation of a driver costs you nothing.');

        $result = $this->find(Channel::UserApp);

        $this->assertStringContainsString('<help_article slug="when-the-driver-cancels"', $result);
        $this->assertStringNotContainsString('refund-policy', $result);
        $this->assertStringNotContainsString('An admin refunds', $result);
    }

    #[Test]
    public function a_driver_never_gets_a_chunk_for_riders_only_and_a_rider_never_gets_a_chunk_for_drivers_only(): void
    {
        $this->article('when-the-driver-cancels', [1, 0], 'The cancellation of a driver costs you nothing.', HelpArticleAudience::Rider);
        $this->article('cancel-an-accepted-trip', [1, 0.2], 'You can cancel a trip before the pickup.', HelpArticleAudience::Driver);
        $this->article('send-a-support-request', [1, 0.3], 'Send a support request from the app.', HelpArticleAudience::AllUsers);

        $this->assertSame(['cancel-an-accepted-trip', 'send-a-support-request'], HelpArticlesBlock::slugs($this->find(Channel::DriverApp)));
        $this->assertSame(['when-the-driver-cancels', 'send-a-support-request'], HelpArticlesBlock::slugs($this->find(Channel::UserApp)));
    }

    #[Test]
    public function a_result_has_the_chunks_of_the_limit_at_most_and_the_limit_is_not_the_limit_of_the_block(): void
    {
        config(['support.articles.tool.limit' => 2, 'support.articles.context.limit' => 0]);
        $this->article('when-the-driver-cancels', [1, 0.1]);
        $this->article('cancel-a-trip', [1, 0.2]);
        $this->article('request-a-trip', [1, 0.3]);

        $this->assertSame(['when-the-driver-cancels', 'cancel-a-trip'], HelpArticlesBlock::slugs($this->find()));
    }

    #[Test]
    public function the_result_has_the_form_of_the_block_of_a_prompt(): void
    {
        $article = $this->article('when-the-driver-cancels', [1, 0.1], 'The cancellation of a driver costs you nothing.', title: 'When your driver cancels the trip');
        HelpArticleChunk::factory()->for($article, 'article')->at(1, 'Request a new trip.')->withVector(FakeVectors::vector([1, 0.2]))->create();

        $result = $this->find();

        $this->assertSame(implode("\n", [
            '<help_articles>',
            '<help_article slug="when-the-driver-cancels" title="When your driver cancels the trip">',
            'The cancellation of a driver costs you nothing.',
            '[...]',
            'Request a new trip.',
            '</help_article>',
            '</help_articles>',
        ]), $result);
        $this->assertSame($result, HelpArticlesBlock::for(RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUERY, 4)));
    }

    #[Test]
    public function the_query_is_embedded_one_time_as_a_query_through_the_embedding_action(): void
    {
        $this->article('when-the-driver-cancels', [1, 0.1]);

        $this->find();

        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs === [self::NORMALIZED]
            && $prompt->providerOptions['input_type'] === 'query');
    }

    #[Test]
    public function a_search_with_no_result_gives_one_line_and_counts(): void
    {
        $turn = TurnChunks::none();
        $this->article('request-a-trip', [0, 1]);

        $this->assertSame(FindHelpArticles::NoMatch, $this->find(turn: $turn));
        $this->assertSame(1, $turn->searches());
        $this->assertSame([], $turn->foundSlugs());
    }

    /**
     * A failed search is a result, not an exception: the run continues, and the model can still answer from the
     * tools of the data.
     */
    #[Test]
    public function a_search_that_failed_gives_one_line_and_counts(): void
    {
        $turn = TurnChunks::none();
        $this->article('apply-to-drive', [1, 0.1], 'Your licence is a photo.');
        EmbedTexts::mock()->shouldReceive('handle')->once()->andThrow(new AiProviderUnavailableException(new Exception('Rate limit exceeded.')));

        $this->assertSame(FindHelpArticles::Unavailable, $this->find(turn: $turn));
        $this->assertSame(1, $turn->searches());
    }

    #[Test]
    public function a_result_of_the_keyword_search_has_a_line_above_its_articles_and_its_articles_are_in_the_turn(): void
    {
        $turn = TurnChunks::none();
        $this->article('when-the-driver-cancels', [0, 1], 'The cancellation of a driver costs you nothing.');
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Rate limit exceeded.')));

        $first = $this->find(turn: $turn);
        $second = $this->find(turn: $turn);

        $this->assertStringStartsWith("<help_articles>\n".HelpArticlesBlock::KeywordsOnly."\n<help_article slug=\"when-the-driver-cancels\"", $first);
        $this->assertStringNotContainsString(HelpArticlesBlock::KeywordsOnly, $second, 'The second result has no new text.');
        $this->assertTrue($turn->articles()->has('when-the-driver-cancels'));
    }

    #[Test]
    #[DataProvider('badQueries')]
    public function a_query_that_is_too_short_or_too_long_is_a_message_to_the_model_and_no_search(mixed $query): void
    {
        Embeddings::fake()->preventStrayEmbeddings();
        $turn = TurnChunks::none();

        try {
            (new FindHelpArticles(Channel::UserApp, $turn))->handle(new Request(['query' => $query]));
            $this->fail('The query passed the validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('query', $exception->errors());
        }

        $this->assertSame(0, $turn->searches());
        Embeddings::assertNothingGenerated();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function badQueries(): array
    {
        return ['two letters' => ['ok'], 'no query' => [null], '301 characters' => [str_repeat('a', 301)], 'a list' => [['cancel']]];
    }

    /**
     * The step limit of the agent is the last guard. Before it, the tool stops a model that searches again and
     * again: the search above the maximum makes no request to the embedding provider.
     */
    #[Test]
    public function above_the_maximum_of_searches_the_tool_makes_no_request_and_says_so(): void
    {
        $turn = TurnChunks::none();
        $this->article('when-the-driver-cancels', [1, 0.1]);

        $this->find(turn: $turn);
        $this->find(query: 'A second query about the trip', turn: $turn);

        EmbedTexts::mock()->shouldReceive('handle')->never();
        $third = $this->find(query: 'A third query about the trip', turn: $turn);

        $this->assertSame('You searched the help articles 2 times for this message. This is the maximum. Answer from the results that you have.', $third);
        $this->assertSame(2, $turn->searches());
    }

    /**
     * The SDK can build the tools of an agent again in a run. The count is in the chunks of the run, so a new tool
     * object does not start it again.
     */
    #[Test]
    public function two_tool_objects_of_one_run_share_the_count_of_the_searches(): void
    {
        $turn = TurnChunks::none();
        $this->article('when-the-driver-cancels', [1, 0.1]);

        $this->find(turn: $turn);
        $this->find(turn: $turn);

        $this->assertStringStartsWith('You searched the help articles 2 times', $this->find(turn: $turn));
    }

    #[Test]
    public function the_chunks_of_a_search_are_chunks_of_the_turn(): void
    {
        $turn = TurnChunks::none();
        $this->article('when-the-driver-cancels', [1, 0.1]);

        $this->assertFalse($turn->articles()->has('when-the-driver-cancels'));

        $this->find(turn: $turn);

        $this->assertTrue($turn->articles()->has('when-the-driver-cancels'));
        $this->assertSame(['when-the-driver-cancels'], $turn->foundSlugs());
    }

    /**
     * Code retrieved a chunk before the prompt, and the model finds it again. The result has the new chunk, and it
     * names the article of the other one.
     */
    #[Test]
    public function a_search_after_a_block_returns_only_new_chunks(): void
    {
        $this->article('when-the-driver-cancels', [1, 0.1], 'It costs you nothing.');
        config(['support.articles.context.limit' => 1]);
        $turn = TurnChunks::ofRetrieved(RetrieveHelpArticles::make()->handle(Channel::UserApp, self::QUERY));
        $this->article('when-no-driver-accepts', [1, 0.2], 'Request the trip again.', title: 'When no driver accepts your trip');

        $result = $this->find(turn: $turn);

        $this->assertSame(implode("\n", [
            '<help_articles>',
            '<help_article slug="when-no-driver-accepts" title="When no driver accepts your trip">',
            'Request the trip again.',
            '</help_article>',
            'The search also found text that you already have above. It is not repeated here. Read it in these articles: when-the-driver-cancels.',
            '</help_articles>',
        ]), $result);
        $this->assertSame('Help articles of that search: when-no-driver-accepts.', HelpArticlesBlock::searchAsOneLine($result));
    }

    #[Test]
    public function a_search_that_finds_only_chunks_of_the_turn_names_their_articles_and_sends_no_text(): void
    {
        $turn = TurnChunks::none();
        $this->article('when-the-driver-cancels', [1, 0.1], 'It costs you nothing.');
        $this->find(turn: $turn);

        $second = $this->find(query: 'A second query about the trip', turn: $turn);

        $this->assertStringContainsString('Read it in these articles: when-the-driver-cancels.', $second);
        $this->assertStringNotContainsString('It costs you nothing.', $second);
        $this->assertTrue($turn->articles()->has('when-the-driver-cancels'));
    }

    #[Test]
    public function above_the_budget_of_the_turn_the_result_says_how_many_chunks_are_left_out(): void
    {
        config(['support.articles.turn.max_chunks' => 1]);
        $this->article('when-the-driver-cancels', [1, 0.1]);
        $this->article('cancel-a-trip', [1, 0.2]);
        $this->article('request-a-trip', [1, 0.3]);

        $result = $this->find();

        $this->assertSame(['when-the-driver-cancels'], HelpArticlesBlock::slugs($result));
        $this->assertStringContainsString('Parts that were found and not sent: 2.', $result);
    }

    #[Test]
    public function the_largest_result_is_below_the_maximum_of_characters(): void
    {
        config(['support.articles.tool.limit' => 40, 'support.articles.turn.max_chunks' => 40, 'support.articles.context.max_tokens' => 2500, 'support.articles.turn.max_tokens' => 3500]);

        // Each chunk has 1,000 characters, so the maximum of tokens of a result decides the count, not the limit.
        foreach (range(1, 12) as $number) {
            $this->article("article-{$number}", [1, $number / 100], str_repeat('The cancellation costs nothing. ', 31).'End '.$number.'.', title: str_repeat('A long title ', 6));
        }

        $result = $this->find();

        $this->assertGreaterThan(5000, mb_strlen($result), 'The result has '.mb_strlen($result).' characters.');
        $this->assertLessThanOrEqual(FindHelpArticles::MaxResultCharacters - mb_strlen(HelpArticlesBlock::KeywordsOnly."\n"), mb_strlen($result), 'The line of the keyword search has its place.');
        $this->assertLessThan(12, count(HelpArticlesBlock::slugs($result)));
    }

    private function find(Channel $channel = Channel::UserApp, string $query = self::QUERY, ?TurnChunks $turn = null): string
    {
        return (new FindHelpArticles($channel, $turn ?? TurnChunks::none()))->handle(new Request(['query' => $query]));
    }

    /**
     * @param  list<float|int>  $direction
     */
    private function article(string $slug, array $direction, string $content = 'A part of a help article.', HelpArticleAudience $audience = HelpArticleAudience::Rider, string $title = 'A help article'): HelpArticle
    {
        $article = HelpArticle::factory()->forAudience($audience)->create(['slug' => $slug, 'title' => $title]);
        HelpArticleChunk::factory()->for($article, 'article')->at(0, $content)->withVector(FakeVectors::vector($direction))->create();

        return $article;
    }
}
