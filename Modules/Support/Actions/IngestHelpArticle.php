<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\EmbeddingLimits;
use Modules\Support\Data\ChunkData;
use Modules\Support\Data\IngestedHelpArticleData;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\ChunkerVersion;
use Modules\Support\HelpArticles\CleanText;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;

/**
 * The ingestion of one help article (ADR 0037 and ADR 0040): the path from the row of the article to the rows that a
 * search can find. It has three parts:
 *
 * 1. Plan: load the article, clean its text, divide it into chunks, and hash the text of each vector
 *    (ChunkData::textToEmbed()). It writes nothing.
 * 2. Embed: a chunk whose hash is in a stored row of the article takes the vector of that row. EmbedTexts makes the
 *    other vectors, and reads the ones that it made before from its cache. So only new text costs money, and a retry
 *    after a failed write costs nothing.
 * 3. Replace: one transaction deletes the rows of the article and inserts the new ones. A search reads the complete old
 *    set or the complete new set. The request to the provider is before the transaction, so no lock waits for it.
 *
 * The transaction locks the article, and compares its content hash with the hash that part 1 read. An article that the
 * import changed or deleted during the request gets nothing: the ingestion of the new text writes its chunks. While an
 * article waits for its new chunks, the search answers from the old ones, and support:articles:status names it. After a
 * change of the audience, only an app that can read the old and the new audience gets the old chunks (ADR 0047).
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
        $chunks = $this->chunker->chunk(CleanText::clean($article->body));
        $texts = [];

        foreach ($chunks as $chunk) {
            $text = $chunk->textToEmbed($article->title);
            $texts[self::hash($text)] = $text;
        }

        $result = IngestedHelpArticleData::fromArray(['slug' => $article->slug, 'chunks' => count($chunks)]);
        $vectors = $this->vectors($article, $texts, $result);
        $result->written = $this->replace($article, $chunks, $vectors);

        return $result;
    }

    /**
     * The hash of a text that the embedding model gets. The model is a column of its own.
     */
    public static function hash(string $text): string
    {
        return hash('sha256', $text);
    }

    /**
     * The vector of each text, by the hash of the text.
     *
     * @param  array<string, string>  $texts  by hash
     * @return array<string, list<float>>
     */
    private function vectors(HelpArticle $article, array $texts, IngestedHelpArticleData $result): array
    {
        $vectors = $article->chunks()
            ->where('embedding_model', EmbedTexts::model())
            ->whereIn('text_hash', array_keys($texts))
            ->get()
            ->mapWithKeys(fn (HelpArticleChunk $chunk): array => [(string) $chunk->text_hash => $chunk->embedding])
            ->all();
        $result->kept = count($vectors);
        $new = array_diff_key($texts, $vectors);

        if ($new === []) {
            return $vectors;
        }

        $made = [];

        foreach (EmbeddingLimits::fromConfig()->requests(array_values($new)) as $request) {
            $embedded = EmbedTexts::make()->handle($request, EmbeddingPurpose::Document);
            $made = [...$made, ...$embedded->vectors];
            $result->embedded += $embedded->sent;
            $result->requests += $embedded->sent > 0 ? 1 : 0;
            $result->tokens += $embedded->tokens;
            $result->cost_usd += $embedded->cost_usd;
        }

        return [...$vectors, ...array_combine(array_keys($new), $made)];
    }

    /**
     * Deletes the chunks of the article and inserts the new ones, in one transaction. False when the article is not the
     * text that the chunks came from: then it writes nothing.
     *
     * @param  list<ChunkData>  $chunks
     * @param  array<string, list<float>>  $vectors  by the hash of the text
     */
    private function replace(HelpArticle $article, array $chunks, array $vectors): bool
    {
        return DB::transaction(function () use ($article, $chunks, $vectors): bool {
            $current = HelpArticle::query()->whereKey($article->id)->lockForUpdate()->value('content_hash');

            if ($current !== $article->content_hash) {
                return false;
            }

            $article->chunks()->delete();

            foreach ($chunks as $chunk) {
                $hash = self::hash($chunk->textToEmbed($article->title));

                $article->chunks()->create([
                    'position' => $chunk->position,
                    'content' => $chunk->content,
                    'audience' => $article->audience,
                    'embedding' => $vectors[$hash],
                    'embedding_model' => EmbedTexts::model(),
                    'article_hash' => $article->content_hash,
                    'text_hash' => $hash,
                    'heading' => $chunk->heading,
                    'anchor' => $chunk->anchor,
                    'section_position' => $chunk->section_position,
                    'chunker' => ChunkerVersion::of($this->chunker),
                ]);
            }

            return true;
        });
    }
}
