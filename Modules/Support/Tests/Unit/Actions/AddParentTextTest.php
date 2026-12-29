<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\AddParentText;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use ValueError;

/**
 * The text around the best chunk of a block (ADR 0055). A test gives the found chunks by their positions, the best first, so
 * no test needs a search. The last tests prove the way from a message to its block.
 */
class AddParentTextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.context.max_tokens' => 2500, 'support.articles.parent.mode' => 'neighbours']);
    }

    #[Test]
    public function by_default_the_mode_is_none_so_the_block_does_not_change_and_no_query_is_made(): void
    {
        $this->assertSame('none', (require module_path('Support', 'config/config.php'))['articles']['parent']['mode']);
        config(['support.articles.parent.mode' => 'none']);
        $found = $this->found($this->article('apply-to-drive', 4), [1]);
        DB::enableQueryLog();

        $this->assertSame($found, AddParentText::make()->handle(Channel::UserApp, $found));
        $this->assertSame([], DB::getQueryLog());
    }

    #[Test]
    public function a_mode_that_does_not_exist_is_an_error(): void
    {
        config(['support.articles.parent.mode' => 'section']);

        $this->expectException(ValueError::class);

        AddParentText::make()->handle(Channel::UserApp, RetrievedHelpArticlesData::without(RetrievalStatus::Completed));
    }

    /**
     * @param  list<int>  $found  the positions of the found chunks, the best first
     * @param  list<int>  $parents  the positions of the parent text
     */
    #[Test]
    #[TestWith(['neighbours', 6, [2], [3, 1]])]
    #[TestWith(['neighbours', 6, [0], [1]])]
    #[TestWith(['neighbours', 6, [5], [4]])]
    #[TestWith(['neighbours', 1, [0], []])]
    #[TestWith(['neighbours', 6, [2, 3], [1]])]
    #[TestWith(['neighbours', 6, [2, 5], [3, 1]])]
    #[TestWith(['article', 6, [2, 5], [0, 1, 3, 4]])]
    #[TestWith(['article', 1, [0], []])]
    public function the_mode_selects_the_text_around_the_best_chunk_and_no_chunk_is_there_two_times(string $mode, int $count, array $found, array $parents): void
    {
        config(['support.articles.parent.mode' => $mode]);

        $with = AddParentText::make()->handle(Channel::UserApp, $this->found($this->article('apply-to-drive', $count), $found));

        $this->assertSame([...$found, ...$parents], $this->positions($with));
        $this->assertSame(count($parents), $with->parentChunks());
        $this->assertSame(RetrieveHelpArticles::estimatedTokens($with->chunks), $with->estimated_tokens);

        foreach (array_slice($with->chunks, count($found)) as $parent) {
            $this->assertSame([true, null, null], [$parent->is_parent_text, $parent->similarity, $parent->score]);
        }
    }

    #[Test]
    public function only_the_best_chunk_brings_text_with_one_query(): void
    {
        $best = $this->found($this->article('apply-to-drive', 3), [1]);
        $other = $this->found($this->article('driver-application-rejected', 3), [1]);
        $found = RetrievedHelpArticlesData::fromArray(['chunks' => [...$best->chunks, ...$other->chunks]]);
        DB::enableQueryLog();

        $with = AddParentText::make()->handle(Channel::UserApp, $found);

        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(
            ['apply-to-drive#1', 'driver-application-rejected#1', 'apply-to-drive#2', 'apply-to-drive#0'],
            array_map(fn (FoundHelpArticleChunkData $chunk): string => $chunk->chunk->article->slug.'#'.$chunk->chunk->position, $with->chunks),
        );
    }

    #[Test]
    public function parent_text_that_does_not_fit_stays_out_and_a_match_never_goes_out(): void
    {
        $article = $this->article('apply-to-drive', 3, [0 => 'Short.', 2 => str_repeat('A long rule. ', 400)]);
        $found = $this->found($article, [1]);

        $this->assertSame([1, 0], $this->positions(AddParentText::make()->handle(Channel::UserApp, $this->withMaximum(500, $found))));
        $this->assertSame([1], $this->positions(AddParentText::make()->handle(Channel::UserApp, $this->withMaximum(1, $found))));
    }

    #[Test]
    public function an_article_that_does_not_fit_gives_the_neighbours(): void
    {
        config(['support.articles.parent.mode' => 'article']);
        $found = $this->found($this->article('apply-to-drive', 6, [5 => str_repeat('A long rule. ', 400)]), [1]);

        $this->assertSame([1, 2, 0], $this->positions(AddParentText::make()->handle(Channel::UserApp, $this->withMaximum(1000, $found))));
    }

    /**
     * The import made the article a policy after the search, and the ingestion did not run yet. The chunks still have the
     * audience of a rider.
     */
    #[Test]
    public function an_article_that_became_an_admin_policy_gives_no_text_to_a_rider(): void
    {
        $article = $this->article('refund-policy', 3);
        $found = $this->found($article, [1]);
        $article->update(['audience' => HelpArticleAudience::Admin]);

        $this->assertSame([1], $this->positions(AddParentText::make()->handle(Channel::UserApp, $found)));
        $this->assertSame([1, 2, 0], $this->positions(AddParentText::make()->handle(Channel::AdminPanel, $found)));
    }

    /**
     * An ingestion between the search and the query deletes the rows and inserts new ones. Position 2 is then the position of a
     * different text.
     */
    #[Test]
    public function the_chunks_of_a_later_ingestion_are_not_mixed_with_the_best_chunk(): void
    {
        $article = $this->article('apply-to-drive', 3);
        $found = $this->found($article, [1]);
        HelpArticleChunk::query()->where('help_article_id', $article->id)->delete();
        $this->chunks($article, 3, []);

        $this->assertSame([1], $this->positions(AddParentText::make()->handle(Channel::UserApp, $found)));
    }

    #[Test]
    public function a_block_with_no_chunk_makes_no_query(): void
    {
        DB::enableQueryLog();
        $empty = RetrievedHelpArticlesData::without(RetrievalStatus::Unavailable);

        $this->assertSame($empty, AddParentText::make()->handle(Channel::UserApp, $empty));
        $this->assertSame([], DB::getQueryLog());
    }

    /**
     * handle() is the way of the search tool, of LookupTrip, and of the drafts.
     */
    #[Test]
    public function the_block_of_a_message_has_parent_text_and_a_search_of_the_model_does_not(): void
    {
        $this->searchable();

        $block = RetrieveHelpArticles::make()->forQuestion(Channel::UserApp, SearchQuestionData::own('What occurs now?'));
        $search = RetrieveHelpArticles::make()->handle(Channel::UserApp, 'What occurs now?', 1);

        $this->assertSame([[1, 2, 0], 2], [$this->positions($block), $block->parentChunks()]);
        $this->assertSame([[1], 0], [$this->positions($search), $search->parentChunks()]);
    }

    #[Test]
    public function a_divided_message_gets_no_parent_text(): void
    {
        $this->searchable();

        $block = RetrieveHelpArticles::make()->forQuestion(Channel::UserApp, SearchQuestionData::fromArray(['text' => 'What occurs now, and when?', 'parts' => ['What occurs now?', 'When does it occur?']]));

        $this->assertSame([[1], 0], [$this->positions($block), $block->parentChunks()]);
    }

    private function searchable(): void
    {
        config(['support.articles.context.limit' => 1, 'support.articles.search.min_similarity' => 0.5]);
        FakeVectors::fake(['what occurs now?' => [1, 0], 'when does it occur?' => [1, 0]]);
        $article = $this->article('apply-to-drive', 3);
        HelpArticleChunk::query()->where('help_article_id', $article->id)->where('position', '!=', 1)->get()
            ->each(fn (HelpArticleChunk $chunk) => $chunk->update(['embedding' => FakeVectors::vector([0, 1])]));
    }

    /**
     * @param  array<int, string>  $contents  by position; each other chunk has a short text
     */
    private function article(string $slug, int $count, array $contents = []): HelpArticle
    {
        $article = HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => $slug]);
        $this->chunks($article, $count, $contents);

        return $article;
    }

    /**
     * @param  array<int, string>  $contents
     */
    private function chunks(HelpArticle $article, int $count, array $contents): void
    {
        for ($position = 0; $position < $count; $position++) {
            HelpArticleChunk::factory()->for($article, 'article')->at($position, $contents[$position] ?? "Part {$position} of the article.")->create();
        }
    }

    /**
     * @param  list<int>  $positions
     */
    private function found(HelpArticle $article, array $positions): RetrievedHelpArticlesData
    {
        $chunks = HelpArticleChunk::query()->with('article')->where('help_article_id', $article->id)->get()->keyBy('position');

        return RetrievedHelpArticlesData::fromArray(['chunks' => array_map(
            fn (int $position): FoundHelpArticleChunkData => FoundHelpArticleChunkData::fromArray(['chunk' => $chunks[$position], 'similarity' => 0.7, 'score' => 0.8]),
            $positions,
        )]);
    }

    private function withMaximum(int $tokens, RetrievedHelpArticlesData $found): RetrievedHelpArticlesData
    {
        config(['support.articles.context.max_tokens' => $tokens]);

        return $found;
    }

    /**
     * @return list<int>
     */
    private function positions(RetrievedHelpArticlesData $retrieved): array
    {
        return array_map(fn (FoundHelpArticleChunkData $found): int => $found->chunk->position, $retrieved->chunks);
    }
}
