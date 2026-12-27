<?php

namespace Modules\Support\Actions;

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
 * calls it when the embedding provider fails. Call that action, and not this one, to search for a user.
 *
 * - One word is sufficient (OR). A question is a sentence, and almost no chunk has each word of it.
 * - The rank is ts_rank_cd(): more points for more matches, and for matches in the heading. The normalization 1 divides
 *   the points by the logarithm of the length, so a long chunk does not win only because it is long. The rank does not
 *   know which word is rare. Two chunks with an equal rank have the sequence of their article and their position, so a search
 *   gives the same list each time.
 * - The text of a user is not a query. to_tsquery() has operators, and a user can type `&` or `(`. PostgreSQL reads the
 *   words from the text with to_tsvector(), and the query is made from those words, each between quotation marks.
 * - The access rule is the rule of the vector search: readableIn(), in the query (ADR 0047).
 * - The condition searchable() is not here: it checks the model of the vector, and this search reads no vector.
 * - A text with no word, or with only words such as "the", gives an empty list.
 */
class SearchHelpArticleChunksByKeyword
{
    use AsFake,
        AsObject;

    /**
     * @return Collection<int, FoundHelpArticleChunkData> the best first, with no similarity
     */
    public function handle(Channel $channel, string $question, int $limit): Collection
    {
        return HelpArticleChunk::query()
            ->readableIn($channel)
            ->with('article:id,slug,title,audience,body,updated_at')
            ->select(['id', 'help_article_id', 'position', 'content', 'audience', 'heading', 'anchor', 'section_position'])
            ->crossJoinSub(self::anyWordOf($question), 'question')
            ->whereRaw('search_vector @@ question.query')
            ->orderByRaw('ts_rank_cd(search_vector, question.query, 1) desc')
            ->orderBy('help_article_id')
            ->orderBy('position')
            ->limit($limit)
            ->get()
            ->toBase()
            ->map(fn (HelpArticleChunk $chunk): FoundHelpArticleChunkData => FoundHelpArticleChunkData::fromArray(['chunk' => $chunk, 'similarity' => null]));
    }

    /**
     * One row with the query of a text: each of its words, with OR between them. The query is null for a text with no
     * word, and then no chunk matches. The text is a binding. PostgreSQL refuses a text that is not valid UTF-8 and a
     * NUL character with an error, so they are removed first.
     */
    private static function anyWordOf(string $text): Builder
    {
        return DB::query()
            ->selectRaw(<<<'SQL'
                string_agg('''' || replace(replace(word, '\', '\\'), '''', '''''') || '''', ' | ')::tsquery as query
                SQL)
            ->fromRaw("unnest(tsvector_to_array(to_tsvector('english', ?))) as word", [str_replace("\0", ' ', mb_scrub($text, 'UTF-8'))]);
    }
}
