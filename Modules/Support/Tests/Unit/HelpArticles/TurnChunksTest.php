<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Tests\Support\MakesHelpArticles;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The chunks of one run: the block of the prompt, and the result of each search of the model (ADR 0042), with one
 * budget for the two (ADR 0043).
 */
class TurnChunksTest extends TestCase
{
    use MakesHelpArticles;

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.turn.max_chunks' => 8, 'support.articles.turn.max_tokens' => 2500]);
    }

    #[Test]
    public function a_run_with_no_block_and_no_search_has_no_article(): void
    {
        $turn = TurnChunks::none();

        $this->assertSame([], $turn->articles()->slugs());
        $this->assertSame(0, $turn->searches());
        $this->assertSame([], $turn->foundSlugs());
    }

    #[Test]
    public function the_articles_of_the_turn_are_the_articles_of_the_block_and_of_each_search(): void
    {
        $turn = TurnChunks::ofRetrieved($this->retrieved(['pay-an-unpaid-trip' => 'Open the trip, and tap Pay.']));

        $this->assertSame(['pay-an-unpaid-trip'], $turn->articles()->slugs());

        $turn->addSearch([$this->foundChunk('when-the-driver-cancels', 'The cancellation costs you nothing.')]);
        $turn->addSearch([$this->foundChunk('cancel-a-trip', 'You can cancel before the pickup.', similarity: 0.45)]);

        $this->assertTrue($turn->articles()->has('pay-an-unpaid-trip'));
        $this->assertTrue($turn->articles()->has('when-the-driver-cancels'));
        $this->assertTrue($turn->articles()->has('cancel-a-trip'));
        $this->assertFalse($turn->articles()->has('payment-methods'));
        $this->assertSame(['when-the-driver-cancels', 'cancel-a-trip'], $turn->foundSlugs());
    }

    #[Test]
    public function a_search_that_failed_and_a_search_with_no_result_count_as_searches(): void
    {
        $turn = TurnChunks::none();

        $turn->addSearch();
        $turn->addSearch([]);
        $turn->addSearch([$this->foundChunk('cancel-a-trip', 'You can cancel before the pickup.')]);

        $this->assertSame(3, $turn->searches());
        $this->assertSame(['cancel-a-trip'], $turn->foundSlugs());
    }

    /**
     * An article can be in the block and in a search, with two chunks. The source opens the section of the chunk
     * with the highest similarity.
     */
    #[Test]
    public function the_section_of_an_article_is_the_section_of_its_nearest_chunk_in_the_block_or_in_a_search(): void
    {
        $id = 7;
        $turn = TurnChunks::ofRetrieved($this->retrieved([]));
        $turn->addSearch([$this->foundChunk('when-the-driver-cancels', 'Request a new trip.', position: 2, similarity: 0.41, articleId: $id, heading: 'What to do', section: 2)]);
        $turn->addSearch([$this->foundChunk('when-the-driver-cancels', 'It costs you nothing.', position: 1, similarity: 0.62, articleId: $id, heading: 'The cost', section: 1)]);

        $this->assertSame(['heading' => 'The cost', 'anchor' => 'the-cost'], $turn->articles()->section('when-the-driver-cancels'));
        $this->assertSame(['when-the-driver-cancels'], $turn->foundSlugs());
    }

    /**
     * The embedding provider can fail between the block and a search. A similarity then compares with nothing.
     */
    #[Test]
    public function with_a_chunk_of_the_keyword_search_the_first_chunk_of_the_turn_gives_the_section(): void
    {
        $id = 7;
        $turn = TurnChunks::none();
        $turn->addSearch([
            $this->foundChunk('when-the-driver-cancels', 'It costs you nothing.', position: 1, similarity: null, articleId: $id, heading: 'The cost', section: 1),
            $this->foundChunk('when-the-driver-cancels', 'Request a new trip.', position: 2, similarity: null, articleId: $id, heading: 'What to do', section: 2),
        ]);
        $turn->addSearch([$this->foundChunk('when-the-driver-cancels', 'The start.', position: 3, similarity: 0.62, articleId: $id, heading: 'The end', section: 3)]);

        $this->assertSame(['heading' => 'The cost', 'anchor' => 'the-cost'], $turn->articles()->section('when-the-driver-cancels'));
    }

    /**
     * Fadi's turn: the search finds two new chunks, and two chunks that the block has. The model gets the new ones.
     */
    #[Test]
    public function a_search_gives_only_the_chunks_that_the_block_does_not_have(): void
    {
        $turn = TurnChunks::ofRetrieved($this->retrieved(['when-the-driver-cancels' => 'It costs you nothing.', 'cancel-a-trip' => 'You can cancel.']));

        $search = $turn->addSearch([
            $this->foundChunk('when-the-driver-cancels', 'It costs you nothing.', similarity: 0.7),
            $this->foundChunk('when-no-driver-accepts', 'Request the trip again.', position: 1, similarity: 0.68),
            $this->foundChunk('when-the-driver-cancels', 'Request a new trip.', position: 1, similarity: 0.6),
        ]);

        $this->assertSame(['when-no-driver-accepts#1', 'when-the-driver-cancels#1'], $this->names($search->new));
        $this->assertSame(['when-the-driver-cancels#0'], $this->names($search->repeated));
        $this->assertSame(['when-the-driver-cancels'], $search->repeatedSlugs());
        $this->assertSame([1, 0], [$turn->repeated(), $turn->leftOut()]);
        $this->assertSame([
            ['when-the-driver-cancels#0', 'cancel-a-trip#0'],
            ['when-no-driver-accepts#1', 'when-the-driver-cancels#1'],
        ], $turn->places());
        $this->assertSame(['when-no-driver-accepts', 'when-the-driver-cancels'], $turn->foundSlugs());
    }

    /**
     * A tool can search for the model (ADR 0044). Its chunks use the budget, and the model keeps its searches.
     */
    #[Test]
    public function a_search_by_code_holds_its_chunks_and_is_not_a_search_of_the_model(): void
    {
        $turn = TurnChunks::none();

        $byCode = $turn->addSearch([$this->foundChunk('cancel-a-trip', 'You can cancel.')], byCode: true);
        $byModel = $turn->addSearch([$this->foundChunk('cancel-a-trip', 'You can cancel.')]);

        $this->assertSame(['cancel-a-trip#0'], $this->names($byCode->new));
        $this->assertSame(['cancel-a-trip#0'], $this->names($byModel->repeated));
        $this->assertSame(1, $turn->searches());
        $this->assertSame([[], ['cancel-a-trip#0'], []], $turn->places());
    }

    #[Test]
    public function a_second_search_does_not_give_a_chunk_of_the_first_search_again(): void
    {
        $turn = TurnChunks::none();
        $turn->addSearch([$this->foundChunk('cancel-a-trip', 'You can cancel.')]);

        $second = $turn->addSearch([$this->foundChunk('cancel-a-trip', 'You can cancel.')]);

        $this->assertSame([], $second->new);
        $this->assertSame(['cancel-a-trip#0'], $this->names($second->repeated));
        $this->assertSame([[], ['cancel-a-trip#0'], []], $turn->places());
    }

    #[Test]
    public function the_turn_has_a_maximum_of_chunks_and_the_farthest_chunks_are_left_out(): void
    {
        config(['support.articles.turn.max_chunks' => 3]);
        $turn = TurnChunks::ofRetrieved($this->retrieved(['pay-an-unpaid-trip' => 'Tap Pay.', 'payment-methods' => 'Oktopus accepts cards.']));

        $search = $turn->addSearch([
            $this->foundChunk('cancel-a-trip', 'You can cancel.', similarity: 0.6),
            $this->foundChunk('request-a-trip', 'Select a pickup point.', similarity: 0.5),
            $this->foundChunk('payment-methods', 'Oktopus accepts cards.', similarity: 0.4),
        ]);

        $this->assertSame(['cancel-a-trip#0'], $this->names($search->new));
        $this->assertSame(1, $search->left_out);
        $this->assertSame(1, $turn->leftOut());
        $this->assertSame(['payment-methods#0'], $this->names($search->repeated), 'A chunk that the turn has needs no room, so it is not left out.');
        $this->assertFalse($turn->articles()->has('request-a-trip'), 'The model did not get this chunk, so its article is not a source of the turn.');
    }

    #[Test]
    public function the_turn_has_a_maximum_of_tokens_and_a_smaller_chunk_gets_its_chance(): void
    {
        $retrieved = $this->retrieved(['pay-an-unpaid-trip' => str_repeat('Tap Pay. ', 30)]);
        $small = $this->foundChunk('request-a-trip', 'Select a pickup point.', similarity: 0.5);
        $budget = RetrieveHelpArticles::estimatedTokens($retrieved->chunks) + RetrieveHelpArticles::estimatedTokens([$small]);
        config(['support.articles.turn.max_tokens' => $budget]);
        $turn = TurnChunks::ofRetrieved($retrieved);

        $search = $turn->addSearch([$this->foundChunk('cancel-a-trip', str_repeat('You can cancel. ', 30), similarity: 0.6), $small]);

        $this->assertSame(['request-a-trip#0'], $this->names($search->new));
        $this->assertSame(1, $search->left_out);
        $this->assertSame($budget, $turn->tokens());
    }

    /**
     * The block is in the prompt before the first search, so the budget cannot cut it. The maximum of the block and
     * the maximum of the turn are two values of the configuration, and this test holds their relation.
     */
    #[Test]
    public function the_block_of_the_configuration_fits_the_budget_of_the_turn(): void
    {
        $articles = require module_path('Support', 'config/config.php');
        $articles = $articles['articles'];

        $this->assertLessThan($articles['turn']['max_tokens'], $articles['context']['max_tokens']);
        $this->assertLessThan($articles['turn']['max_chunks'], $articles['context']['limit']);
    }

    #[Test]
    public function the_block_of_one_run_is_not_in_the_chunks_of_a_different_run(): void
    {
        $first = TurnChunks::ofRetrieved($this->retrieved());
        $second = TurnChunks::none();

        $first->addSearch([$this->foundChunk('cancel-a-trip', 'You can cancel before the pickup.')]);

        $this->assertSame([], $second->articles()->slugs());
        $this->assertSame(0, $second->searches());
    }

    /**
     * @param  list<FoundHelpArticleChunkData>  $chunks
     * @return list<string>
     */
    private function names(array $chunks): array
    {
        return array_map(fn (FoundHelpArticleChunkData $found): string => $found->chunk->article->slug.'#'.$found->chunk->position, $chunks);
    }

    /**
     * Parent text has no similarity and no score (ADR 0055). In the list of articles(), one such chunk would turn the sort off.
     */
    #[Test]
    public function parent_text_does_not_change_the_section_of_a_source_and_a_search_does_not_send_it_again(): void
    {
        $id = 7;
        $match = $this->foundChunk('apply-to-drive', 'You get an email.', position: 5, similarity: 0.6, articleId: $id, heading: 'The decision', section: 5);
        $parent = $this->foundChunk('apply-to-drive', 'An admin checks it.', position: 4, similarity: null, articleId: $id, heading: 'The review', section: 4);
        $parent->is_parent_text = true;
        $turn = TurnChunks::ofRetrieved(RetrievedHelpArticlesData::fromArray(['chunks' => [$match, $parent]]));

        $this->assertSame(['heading' => 'The decision', 'anchor' => 'the-decision'], $turn->articles()->section('apply-to-drive'));

        $better = $this->foundChunk('apply-to-drive', 'An admin checks it.', position: 4, similarity: 0.7, articleId: $id, heading: 'The review', section: 4);
        $search = $turn->addSearch([$better]);

        $this->assertSame([[], ['apply-to-drive#4']], [$this->names($search->new), $this->names($search->repeated)]);
        $this->assertSame(['heading' => 'The review', 'anchor' => 'the-review'], $turn->articles()->section('apply-to-drive'), 'The search found the chunk now, so its section can be the section of the source.');
    }

    #[Test]
    public function parent_text_counts_in_the_maximum_of_tokens_and_not_in_the_maximum_of_chunks(): void
    {
        config(['support.articles.turn.max_chunks' => 2]);
        $match = $this->foundChunk('apply-to-drive', 'You get an email.', position: 5);
        $parents = array_map(fn (int $position): FoundHelpArticleChunkData => $this->foundChunk('apply-to-drive', 'A part.', position: $position, similarity: null), [3, 4]);
        array_walk($parents, fn (FoundHelpArticleChunkData $parent): bool => $parent->is_parent_text = true);
        $block = RetrievedHelpArticlesData::fromArray(['chunks' => [$match, ...$parents]]);
        $new = $this->foundChunk('cancel-a-trip', 'You can cancel.');

        $this->assertCount(1, TurnChunks::ofRetrieved($block)->addSearch([$new])->new);

        config(['support.articles.turn.max_tokens' => RetrieveHelpArticles::estimatedTokens($block->chunks)]);
        $this->assertSame(1, TurnChunks::ofRetrieved($block)->addSearch([$new])->left_out);
    }

    /**
     * The reranker can put a chunk with a lower similarity first (ADR 0052).
     */
    #[Test]
    public function with_the_reranker_the_section_is_the_section_of_the_chunk_with_the_best_score(): void
    {
        $id = 7;
        $cost = $this->foundChunk('when-the-driver-cancels', 'It costs you nothing.', position: 1, similarity: 0.41, articleId: $id, heading: 'The cost', section: 1);
        $next = $this->foundChunk('when-the-driver-cancels', 'Request a new trip.', position: 2, similarity: 0.62, articleId: $id, heading: 'What to do', section: 2);
        $cost->score = 0.9;
        $next->score = 0.6;

        $turn = TurnChunks::none();
        $turn->addSearch([$next]);
        $turn->addSearch([$cost]);
        $this->assertSame(['heading' => 'The cost', 'anchor' => 'the-cost'], $turn->articles()->section('when-the-driver-cancels'));

        // The reranker failed for the second search: no number compares the two chunks, so the sequence decides.
        $cost->score = null;
        $this->assertSame(['heading' => 'What to do', 'anchor' => 'what-to-do'], $turn->articles()->section('when-the-driver-cancels'));
    }
}
