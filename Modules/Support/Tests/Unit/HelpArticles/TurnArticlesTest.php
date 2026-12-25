<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\UserStateData;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\HelpArticles\TurnArticles;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Enums\Role;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The help articles of one turn (ADR 0041): the articles of the chunks in the block of its prompt.
 */
class TurnArticlesTest extends TestCase
{
    use MakesHelpArticles;

    #[Test]
    public function the_articles_of_a_retrieval_are_the_articles_of_its_chunks(): void
    {
        $turn = TurnArticles::ofRetrieved($this->retrieved(['pay-an-unpaid-trip' => 'Tap Pay.', 'payment-methods' => 'Oktopus accepts cards.']));

        $this->assertSame(['pay-an-unpaid-trip', 'payment-methods'], $turn->slugs());
        $this->assertTrue($turn->has('payment-methods'));
        $this->assertFalse($turn->has('refund-policy'));
    }

    /**
     * The chunks are in the sequence of their similarity. The section of an article is the section of its first
     * chunk in that sequence, not of its first chunk in the article.
     */
    #[Test]
    public function the_section_of_an_article_is_the_section_of_its_nearest_chunk(): void
    {
        $turn = TurnArticles::ofRetrieved(RetrievedHelpArticlesData::fromArray(['chunks' => [
            $this->foundChunk('cancel-a-trip', 'A cancellation costs nothing.', position: 3, similarity: 0.61, heading: 'The cost of a cancellation', section: 3),
            $this->foundChunk('cancel-a-trip', 'Select "Cancel trip".', position: 1, similarity: 0.48, heading: 'How to cancel', section: 1),
        ]]));

        $this->assertSame(['heading' => 'The cost of a cancellation', 'anchor' => 'the-cost-of-a-cancellation'], $turn->section('cancel-a-trip'));
    }

    #[Test]
    public function an_article_whose_nearest_chunk_is_before_the_first_heading_has_no_section(): void
    {
        $turn = TurnArticles::ofRetrieved(RetrievedHelpArticlesData::fromArray(['chunks' => [
            $this->foundChunk('cancel-a-trip', 'You can cancel a trip before the pickup.', similarity: 0.61),
            $this->foundChunk('cancel-a-trip', 'A cancellation costs nothing.', position: 3, similarity: 0.48, heading: 'The cost of a cancellation', section: 3),
        ]]));

        $this->assertTrue($turn->has('cancel-a-trip'));
        $this->assertNull($turn->section('cancel-a-trip'));
        $this->assertNull($turn->section('refund-policy'));
    }

    #[Test]
    public function a_retrieval_with_no_chunk_a_failed_search_and_a_retrieval_that_is_off_have_no_article(): void
    {
        foreach (RetrievalStatus::cases() as $status) {
            $this->assertSame([], TurnArticles::ofRetrieved(RetrievedHelpArticlesData::without($status))->slugs(), $status->value);
        }

        $this->assertSame([], TurnArticles::none()->slugs());
    }

    /**
     * The transcript reads the articles of a stored turn from its stored prompt. The block has the slugs and not the
     * rank of its chunks, so an article of a stored turn has no section.
     */
    #[Test]
    public function the_articles_of_a_stored_prompt_are_the_slugs_of_its_block_with_no_section(): void
    {
        $retrieved = RetrievedHelpArticlesData::fromArray(['chunks' => [
            $this->foundChunk('cancel-a-trip', 'A cancellation costs nothing.', position: 3, heading: 'The cost of a cancellation', section: 3),
            $this->foundChunk('payment-methods', 'Oktopus accepts cards.'),
        ]]);
        $prompt = QuestionPrompt::for('What does a cancellation cost?', now()->toImmutable(), new UserStateData([Role::Rider]), articles: $retrieved);

        $turn = TurnArticles::ofPrompt($prompt);

        $this->assertSame(TurnArticles::ofRetrieved($retrieved)->slugs(), $turn->slugs());
        $this->assertNull($turn->section('cancel-a-trip'));
        $this->assertSame([], TurnArticles::ofPrompt('Task: answer.')->slugs());
    }
}
