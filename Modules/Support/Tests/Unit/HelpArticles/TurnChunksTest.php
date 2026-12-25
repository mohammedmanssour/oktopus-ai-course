<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Tests\Support\MakesHelpArticles;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The chunks of one run: the block of the prompt, and the result of each search of the model (ADR 0042).
 */
class TurnChunksTest extends TestCase
{
    use MakesHelpArticles;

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

    #[Test]
    public function the_block_of_one_run_is_not_in_the_chunks_of_a_different_run(): void
    {
        $first = TurnChunks::ofRetrieved($this->retrieved());
        $second = TurnChunks::none();

        $first->addSearch([$this->foundChunk('cancel-a-trip', 'You can cancel before the pickup.')]);

        $this->assertSame([], $second->articles()->slugs());
        $this->assertSame(0, $second->searches());
    }
}
