<?php

namespace Modules\Support\Evals;

use Illuminate\Support\Collection;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\EmbeddingLimits;
use Modules\Ai\Support\Similarity;
use Modules\Support\Actions\SearchHelpArticleChunks;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Enums\ChunkSearchMode;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\CleanText;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use Modules\Users\Enums\Channel;

/**
 * The chunk search on an index that is in the memory of this process, for the measurement of a chunk size (ADR 0039).
 * support:articles:measure makes one for each setting of the chunker. It writes no row, so a measurement cannot change
 * the index that the assistant reads.
 *
 * Only the source of the chunks is different. The question, its vector, the minimum similarity, and the limit are the
 * code of SearchHelpArticleChunks. The rank is exact: PHP compares the vector of the question with each chunk that the
 * channel can read.
 *
 * It is a vector search in each mode of the configuration (ADR 0051). The keyword search reads the table, so a merge would
 * mix the chunks of two sizes.
 */
final class SearchChunksInMemory extends SearchHelpArticleChunks
{
    /**
     * @param  list<HelpArticleChunk>  $chunks  chunks that are in no table, with their article
     * @param  list<list<float>>  $vectors  the vector of each chunk, in the same sequence
     * @param  int  $tokens  the input tokens that the AI provider counted for the vectors
     */
    private function __construct(
        public readonly array $chunks,
        private readonly array $vectors,
        public readonly int $tokens,
    ) {}

    /**
     * Divides each help article with the chunker, and embeds the chunks. This is a paid request: approximately the
     * tokens of all articles.
     *
     * @throws AiProviderUnavailableException when the AI provider failed or refused
     * @throws AiProviderTimeoutException when the AI provider did not answer in time
     */
    public static function of(Chunker $chunker): self
    {
        $chunks = [];
        $texts = [];

        foreach (HelpArticle::query()->orderBy('slug')->get() as $article) {
            foreach ($chunker->chunk(CleanText::clean($article->body)) as $chunk) {
                $chunks[] = (new HelpArticleChunk([
                    'help_article_id' => $article->id,
                    'position' => $chunk->position,
                    'content' => $chunk->content,
                    'audience' => $article->audience,
                    'heading' => $chunk->heading,
                    'anchor' => $chunk->anchor,
                    'section_position' => $chunk->section_position,
                ]))->setRelation('article', $article);
                $texts[] = $chunk->textToEmbed($article->title);
            }
        }

        $vectors = [];
        $tokens = 0;

        foreach (EmbeddingLimits::fromConfig()->requests($texts) as $request) {
            $embedded = EmbedTexts::make()->handle($request, EmbeddingPurpose::Document);
            $vectors = [...$vectors, ...$embedded->vectors];
            $tokens += $embedded->tokens;
        }

        return new self($chunks, $vectors, $tokens);
    }

    protected function mode(): ChunkSearchMode
    {
        return ChunkSearchMode::Vector;
    }

    protected function nearest(Channel $channel, array $vector, float $minSimilarity, int $limit): Collection
    {
        $audiences = HelpArticleAudience::readableIn($channel);
        $found = [];

        foreach ($this->chunks as $index => $chunk) {
            if (! in_array($chunk->audience, $audiences, true)) {
                continue;
            }

            $similarity = Similarity::cosine($vector, $this->vectors[$index]);

            if ($similarity >= $minSimilarity) {
                $found[] = FoundHelpArticleChunkData::fromArray(['chunk' => $chunk, 'similarity' => $similarity]);
            }
        }

        return collect($found)->sortByDesc('similarity')->take($limit)->values();
    }
}
