<?php

namespace Modules\Support\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Data\EmbeddedTextsData;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\EmbeddingLimits;
use Modules\Support\Data\ChunkData;
use Modules\Support\Data\IngestedHelpArticleData;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\CleanText;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;

/**
 * The ingestion of one help article (ADR 0037): the path from the row of the article to the rows that a search can
 * find. It has five stages:
 *
 * 1. Load: the title, the audience, the body, and the content hash of the row that the import wrote.
 * 2. Clean: CleanText removes what is not content.
 * 3. Chunk: the Chunker of the container divides the text into chunks.
 * 4. Embed: EmbedTexts makes one vector for each chunk, with the purpose Document. The chunks of one article go in
 *    one request, when they are below the limits of a request (EmbeddingLimits).
 * 5. Store: one row for each chunk in `help_article_chunks`, with its vector, the model, the audience of the
 *    article, and the content hash that stage 1 read.
 *
 * Each vector exists before the first write. So an error of the AI provider writes nothing, and the chunks that the
 * article had before stay as they were.
 *
 * The store stage writes each chunk by its article and its position: the row at a position gets the new chunk, and
 * a position with no row gets a new row. It writes only when the content hash of the article is still the hash of
 * stage 1. An article that the import changed or deleted during the request gets nothing: the ingestion of the new
 * text writes its chunks.
 */
class IngestHelpArticle
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly Chunker $chunker) {}

    /**
     * @throws AiProviderUnavailableException when the AI provider failed or refused: nothing was written
     * @throws AiProviderTimeoutException when the AI provider did not answer in time: nothing was written
     */
    public function handle(HelpArticle $article): IngestedHelpArticleData
    {
        $hash = $article->content_hash;
        $chunks = $this->chunker->chunk(CleanText::clean($article->body));
        $result = IngestedHelpArticleData::fromArray(['slug' => $article->slug, 'chunks' => count($chunks)]);

        $vectors = [];
        $model = EmbedTexts::model();

        foreach ($this->requests($chunks) as $texts) {
            $embedded = EmbedTexts::make()->handle($texts, EmbeddingPurpose::Document);
            $vectors = [...$vectors, ...$embedded->vectors];
            $model = $embedded->model;
            $this->count($result, $embedded);
        }

        if (! HelpArticle::query()->whereKey($article->id)->where('content_hash', $hash)->exists()) {
            return $result;
        }

        foreach ($chunks as $index => $chunk) {
            HelpArticleChunk::query()->updateOrCreate(
                ['help_article_id' => $article->id, 'position' => $chunk->position],
                [
                    'content' => $chunk->content,
                    'audience' => $article->audience,
                    'embedding' => $vectors[$index],
                    'embedding_model' => $model,
                    'article_hash' => $hash,
                ],
            );
        }

        $result->written = true;

        return $result;
    }

    /**
     * The texts of the chunks, divided into requests: each request is below the most texts and the most tokens of
     * one request to the embedding model. A help article of Oktopus gives one request.
     *
     * @param  list<ChunkData>  $chunks
     * @return list<list<string>>
     */
    private function requests(array $chunks): array
    {
        $limits = EmbeddingLimits::fromConfig();
        $requests = [];
        $texts = [];
        $tokens = 0;

        foreach ($chunks as $chunk) {
            $size = EmbeddingLimits::maxTokensOf($chunk->content);

            if ($texts !== [] && (count($texts) === $limits->maxRequestTexts || $tokens + $size > $limits->maxRequestTokens)) {
                $requests[] = $texts;
                $texts = [];
                $tokens = 0;
            }

            $texts[] = $chunk->content;
            $tokens += $size;
        }

        if ($texts !== []) {
            $requests[] = $texts;
        }

        return $requests;
    }

    private function count(IngestedHelpArticleData $result, EmbeddedTextsData $embedded): void
    {
        $result->requests++;
        $result->tokens += $embedded->tokens;
        $result->cost_usd += $embedded->cost_usd;
    }
}
