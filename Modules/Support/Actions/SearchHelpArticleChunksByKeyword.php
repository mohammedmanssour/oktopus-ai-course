<?php

namespace Modules\Support\Actions;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;

/**
 * Finds the chunks of the help articles that have a word of a question, for a request of one channel (ADR 0050). It
 * makes no request to an AI provider: PostgreSQL has the words of each chunk in `search_vector`. SearchHelpArticleChunks
 * calls it when the embedding provider fails, and for the second list of a hybrid search (ADR 0051). Call that action, and
 * not this one, to search for a user.
 *
 * - One word is sufficient (OR). A question is a sentence, and almost no chunk has each word of it.
 * - forExactTerms() has a different query: one phrase for each exact term. The words of a phrase must be next to each other,
 *   so `expired_card` does not find each chunk about a card.
 * - The rank is ts_rank_cd(): more points for more matches, and for matches in the heading. The normalization 1 divides
 *   the points by the logarithm of the length, so a long chunk does not win only because it is long. The rank does not
 *   know which word is rare. Two chunks with an equal rank have the sequence of their article and their position, so a search
 *   gives the same list each time.
 * - The text of a user is not a query. to_tsquery() has operators, and a user can type `&` or `(`. PostgreSQL reads the
 *   words from the text with to_tsvector(), and the query is made from those words, each between quotation marks.
 * - The access rule is the rule of the vector search: readableIn(), in the query (ADR 0047).
 * - The condition searchable() checks the model of the vector. The fallback reads no vector, so it does not have the
 *   condition. With the vector of the question, each chunk gets its similarity, and the condition is necessary.
 * - A text with no word, or with only words such as "the", gives an empty list.
 */
class SearchHelpArticleChunksByKeyword
{
    use AsFake,
        AsObject;

    /**
     * @param  ?list<float>  $vector  the vector of the question, for the similarity of each chunk; null when there is none
     * @return Collection<int, FoundHelpArticleChunkData> the best first, with no similarity when there is no vector
     */
    public function handle(Channel $channel, string $question, int $limit, ?array $vector = null): Collection
    {
        return $this->matching($channel, self::anyWordOf($question), $limit, $vector);
    }

    /**
     * The chunks that have one of the exact terms as a phrase.
     *
     * @param  list<string>  $terms  the exact terms of the words of the user (ExactTerms)
     * @param  ?list<float>  $vector  the vector of the question, for the similarity of each chunk; null when there is none
     * @return Collection<int, FoundHelpArticleChunkData> the best first; empty when there is no term
     */
    public function forExactTerms(Channel $channel, array $terms, int $limit, ?array $vector = null): Collection
    {
        return $terms === [] ? new Collection : $this->matching($channel, self::anyPhraseOf($terms), $limit, $vector);
    }

    /**
     * @param  Builder  $words  one row with the query, in the column `query`
     * @param  ?list<float>  $vector
     * @return Collection<int, FoundHelpArticleChunkData>
     */
    private function matching(Channel $channel, Builder $words, int $limit, ?array $vector): Collection
    {
        return HelpArticleChunk::query()
            ->readableIn($channel)
            ->with('article:id,slug,title,audience,body,updated_at')
            ->select(['id', 'help_article_id', 'position', 'content', 'audience', 'heading', 'anchor', 'section_position'])
            ->when($vector !== null, fn (EloquentBuilder $query): EloquentBuilder => $query->searchable()->selectVectorDistance('embedding', (array) $vector, 'distance'))
            ->crossJoinSub($words, 'question')
            ->whereRaw('search_vector @@ question.query')
            ->orderByRaw('ts_rank_cd(search_vector, question.query, 1) desc')
            ->orderBy('help_article_id')
            ->orderBy('position')
            ->limit($limit)
            ->get()
            ->toBase()
            ->map(fn (HelpArticleChunk $chunk): FoundHelpArticleChunkData => FoundHelpArticleChunkData::fromArray([
                'chunk' => $chunk,
                'similarity' => $vector === null ? null : 1 - (float) $chunk->getAttribute('distance'),
            ]));
    }

    /**
     * One row with the query of a text: each of its words, with OR between them. The query is null for a text with no
     * word, and then no chunk matches. The text is a binding.
     */
    private static function anyWordOf(string $text): Builder
    {
        return DB::query()
            ->selectRaw(<<<'SQL'
                string_agg('''' || replace(replace(word, '\', '\\'), '''', '''''') || '''', ' | ')::tsquery as query
                SQL)
            ->fromRaw("unnest(tsvector_to_array(to_tsvector('english', ?))) as word", [self::valid($text)]);
    }

    /**
     * One row with the query of the exact terms: one phrase for each term, with OR between them. phraseto_tsquery() reads
     * no operator from the text, and each term is a binding.
     *
     * @param  non-empty-list<string>  $terms
     */
    private static function anyPhraseOf(array $terms): Builder
    {
        return DB::query()->selectRaw(
            implode(' || ', array_fill(0, count($terms), "phraseto_tsquery('english', ?)")).' as query',
            array_map(self::valid(...), $terms),
        );
    }

    /**
     * PostgreSQL refuses a text that is not valid UTF-8 and a NUL character with an error, so they are removed first.
     */
    private static function valid(string $text): string
    {
        return str_replace("\0", ' ', mb_scrub($text, 'UTF-8'));
    }
}
