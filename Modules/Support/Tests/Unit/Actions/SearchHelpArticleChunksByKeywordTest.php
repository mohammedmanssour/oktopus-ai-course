<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Modules\Support\Actions\SearchHelpArticleChunksByKeyword;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The keyword search (ADR 0050). Each test forbids an embedding request: this search runs when the provider is down.
 */
class SearchHelpArticleChunksByKeywordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Embeddings::fake()->preventStrayEmbeddings();
    }

    #[Test]
    public function a_chunk_with_one_word_of_the_question_is_a_result_with_its_article_and_no_similarity_and_no_vector(): void
    {
        $this->chunk('Tap Pay to settle the trip.', slug: 'pay-an-unpaid-trip');
        $this->chunk('Your licence is a photo or a PDF.');

        $found = $this->search('How do I pay it?');

        $this->assertCount(1, $found);
        $this->assertSame('pay-an-unpaid-trip', $found[0]->chunk->article->slug);
        $this->assertNull($found[0]->similarity);
        $this->assertArrayNotHasKey('embedding', $found[0]->chunk->getAttributes());
        Embeddings::assertNothingGenerated();
    }

    #[Test]
    #[DataProvider('wordForms')]
    public function a_different_form_of_a_word_matches(string $question): void
    {
        $this->chunk('Oktopus cancels a trip when no driver accepts it.');

        $this->assertCount(1, $this->search($question));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wordForms(): array
    {
        return ['the past' => ['cancelled'], 'the plural' => ['drivers'], 'capital letters' => ['CANCEL'], 'the form with -ing' => ['accepting']];
    }

    #[Test]
    public function a_code_matches_by_its_parts_also_with_an_error_in_one_part(): void
    {
        $this->chunk('| `insufficient_funds` | Add money, or use a different card. |');

        $this->assertCount(1, $this->search('insufficient_funds'));
        $this->assertCount(1, $this->search('insuficient_funds'));
    }

    #[Test]
    public function the_search_of_exact_terms_needs_the_words_of_one_term_next_to_each_other(): void
    {
        $this->chunk('| `expired_card` | Use a different card. |');
        $this->chunk('The code card_declined.');
        $this->chunk('Your card is not expired.');

        $this->assertSame(['| `expired_card` | Use a different card. |'], $this->contents($this->searchTerms(['expired_card'])));
        $this->assertCount(2, $this->searchTerms(['expired_card', 'card_declined']));
        $this->assertCount(0, $this->searchTerms(['expird_card']));
        $this->assertCount(0, $this->searchTerms([]));
    }

    #[Test]
    public function an_exact_term_with_an_operator_or_a_text_that_is_not_valid_is_no_error(): void
    {
        $this->chunk('Tap Pay to settle the trip.');

        foreach (["it's | & ! (", "\0", "\xB1", "'); drop table trips; --", 'the'] as $term) {
            $this->assertCount(0, $this->searchTerms([$term]), $term);
        }

        $this->assertCount(1, $this->searchTerms(['| & (', 'tap pay']));
    }

    #[Test]
    public function a_chunk_with_more_words_of_the_question_is_first_and_a_word_in_the_heading_has_more_weight(): void
    {
        $this->chunk('A refund goes to your card.');
        $this->chunk('A refund of a cancelled trip goes to your card.');
        $this->chunk('It goes to your card.', attributes: ['heading' => 'The refund of a cancelled trip']);

        $this->assertSame(
            ['It goes to your card.', 'A refund of a cancelled trip goes to your card.', 'A refund goes to your card.'],
            $this->contents($this->search('refund for a cancelled trip')),
        );
    }

    #[Test]
    public function chunks_with_an_equal_rank_have_the_sequence_of_their_article_and_their_position_and_the_limit_is_used(): void
    {
        $article = HelpArticle::factory()->create();
        HelpArticleChunk::factory()->for($article, 'article')->at(2, 'Pay with a card, part C.')->create();
        HelpArticleChunk::factory()->for($article, 'article')->at(0, 'Pay with a card, part A.')->create();
        HelpArticleChunk::factory()->for($article, 'article')->at(1, 'Pay with a card, part B.')->create();

        $this->assertSame(['Pay with a card, part A.', 'Pay with a card, part B.'], $this->contents($this->search('pay', limit: 2)));
    }

    /**
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('channels')]
    public function each_channel_gets_only_its_audiences(Channel $channel, array $expected): void
    {
        foreach (['Pay, for admins.' => HelpArticleAudience::Admin, 'Pay, for riders.' => HelpArticleAudience::Rider, 'Pay, for drivers.' => HelpArticleAudience::Driver, 'Pay, for all users.' => HelpArticleAudience::AllUsers] as $content => $audience) {
            $this->chunk($content, $audience);
        }

        $this->assertEqualsCanonicalizing($expected, $this->contents($this->search('pay', $channel)));
    }

    /**
     * @return array<string, array{Channel, list<string>}>
     */
    public static function channels(): array
    {
        return [
            'the user app' => [Channel::UserApp, ['Pay, for riders.', 'Pay, for all users.']],
            'the driver app' => [Channel::DriverApp, ['Pay, for drivers.', 'Pay, for all users.']],
            'the admin panel' => [Channel::AdminPanel, ['Pay, for admins.', 'Pay, for riders.', 'Pay, for drivers.', 'Pay, for all users.']],
        ];
    }

    /**
     * The two directions of a changed audience (ADR 0047): the text was for admins, and the article is for admins now.
     */
    #[Test]
    public function a_rider_gets_no_chunk_when_the_audience_of_the_chunk_or_of_its_article_is_admin(): void
    {
        $this->chunk('Pay: an old text for admins.', HelpArticleAudience::Rider, ['audience' => HelpArticleAudience::Admin]);
        $this->chunk('Pay: an old text for riders.', HelpArticleAudience::Admin, ['audience' => HelpArticleAudience::Rider]);

        $this->assertSame([], $this->contents($this->search('pay')));
        $this->assertCount(2, $this->search('pay', Channel::AdminPanel));
    }

    #[Test]
    #[DataProvider('textsWithOperators')]
    public function the_text_of_a_user_is_never_an_operator_of_the_query(string $question): void
    {
        $this->chunk('Tap Pay to settle the trip.');
        $this->chunk('Your licence is a photo.');

        $this->assertSame(['Tap Pay to settle the trip.'], $this->contents($this->search($question)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function textsWithOperators(): array
    {
        return [
            'and' => ['pay & zebra'],
            'or, and an open parenthesis' => ['| pay | ('],
            'not' => ['!pay'],
            'a prefix' => ['pay:*'],
            'a sequence' => ['zebra <-> pay'],
            'quotation marks' => ["it's 'pay' \"now\""],
            'a backslash' => ['pay \\ \\\' zebra'],
            'a link with an operator' => ['pay http://example.com/x?a=1&b=2'],
            'SQL' => ["pay'); drop table help_article_chunks; --"],
            'a NUL character' => ["pay\0now"],
            'a text that is not valid UTF-8' => ["\xff pay"],
        ];
    }

    #[Test]
    #[DataProvider('textsWithNoWord')]
    public function a_text_with_no_word_of_a_chunk_gives_an_empty_list(string $question): void
    {
        $this->chunk('Tap Pay to settle the trip.');

        $this->assertSame([], $this->contents($this->search($question)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function textsWithNoWord(): array
    {
        return ['an empty text' => [''], 'signs' => ['| & ! ( ) \' :'], 'only common words' => ['how do I do it?'], 'Arabic' => ['كيف أدفع؟'], 'a different word' => ['zebra']];
    }

    #[Test]
    public function a_chunk_with_a_vector_of_a_different_model_is_a_result(): void
    {
        $this->chunk('Tap Pay to settle the trip.', attributes: ['embedding_model' => 'voyage-3.5']);

        $this->assertCount(1, $this->search('pay'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function chunk(string $content, HelpArticleAudience $audience = HelpArticleAudience::Rider, array $attributes = [], ?string $slug = null): void
    {
        $article = HelpArticle::factory()->forAudience($audience)->create($slug === null ? [] : ['slug' => $slug]);
        HelpArticleChunk::factory()->for($article, 'article')->at(0, $content)->create($attributes);
    }

    /**
     * @return list<FoundHelpArticleChunkData>
     */
    private function search(string $question, Channel $channel = Channel::UserApp, int $limit = 8): array
    {
        return array_values(SearchHelpArticleChunksByKeyword::make()->handle($channel, $question, $limit)->all());
    }

    /**
     * @param  list<FoundHelpArticleChunkData>  $found
     * @return list<string>
     */
    private function contents(array $found): array
    {
        return array_map(fn (FoundHelpArticleChunkData $chunk): string => $chunk->chunk->content, $found);
    }

    /**
     * @param  list<string>  $terms
     * @return list<FoundHelpArticleChunkData>
     */
    private function searchTerms(array $terms): array
    {
        return array_values(SearchHelpArticleChunksByKeyword::make()->forExactTerms(Channel::UserApp, $terms, 10)->all());
    }
}
