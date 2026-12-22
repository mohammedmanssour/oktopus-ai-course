<?php

namespace Modules\Support\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\EmbeddingLimits;
use Modules\Support\Data\EmbeddedHelpArticlesData;
use Modules\Support\Models\HelpArticle;

/**
 * Writes a vector for each help article that has no current embedding (ADR 0032), with the model and the content
 * hash that the vector came from. An article with a current vector is not sent: a second run makes no request.
 *
 * - The articles go to EmbedTexts in batches: BatchSize articles at most, and below the token limit of one
 *   request. Each batch is one request, and its vectors are written before the next request. So a provider
 *   error after the first batch keeps the vectors of the first batch, and a retry sends only the rest.
 * - An article above the maximum input of the model is not sent. It is in the result, and it stays out of the
 *   search until its text is divided (Module 12). One long article does not stop the others.
 * - A vector is written only when the content hash of the article is still the hash that the action read. An
 *   article that the import changed during the request keeps no vector, and the next run sends its new text.
 */
class EmbedHelpArticles
{
    use AsFake;
    use AsObject;

    /** The articles of one request: below the limit of 1,000 texts, and a request of a few seconds. */
    public const int BatchSize = 20;

    /**
     * @param  bool  $all  true to embed each article again, for a change of the embedding model
     *
     * @throws AiProviderUnavailableException when the AI provider failed or refused: the earlier batches keep their vectors
     * @throws AiProviderTimeoutException when the AI provider did not answer in time
     */
    public function handle(bool $all = false): EmbeddedHelpArticlesData
    {
        $limits = EmbeddingLimits::fromConfig();
        $result = EmbeddedHelpArticlesData::fromArray([]);
        $batch = [];
        $batchTokens = 0;

        $articles = HelpArticle::query()
            ->unless($all, fn ($query) => $query->withoutCurrentEmbedding())
            ->select(['id', 'slug', 'title', 'body', 'content_hash'])
            ->lazyById(100);

        foreach ($articles as $article) {
            $text = $article->textToEmbed();

            if (! $limits->fits($text)) {
                $result->too_long[] = $article->slug;

                continue;
            }

            $tokens = EmbeddingLimits::maxTokensOf($text);

            if ($batch !== [] && (count($batch) === self::BatchSize || $batchTokens + $tokens > $limits->maxRequestTokens)) {
                $this->embed($batch, $result);
                $batch = [];
                $batchTokens = 0;
            }

            $batch[] = $article;
            $batchTokens += $tokens;
        }

        if ($batch !== []) {
            $this->embed($batch, $result);
        }

        return $result;
    }

    /**
     * Makes the vectors of one batch in one request, and writes each one with its model and its hash.
     *
     * @param  list<HelpArticle>  $articles
     */
    private function embed(array $articles, EmbeddedHelpArticlesData $result): void
    {
        $embedded = EmbedTexts::make()->handle(
            array_map(fn (HelpArticle $article): string => $article->textToEmbed(), $articles),
            EmbeddingPurpose::Document,
        );

        $result->requests++;
        $result->tokens += $embedded->tokens;
        $result->cost_usd += $embedded->cost_usd;

        foreach ($articles as $index => $article) {
            $written = HelpArticle::query()
                ->whereKey($article->id)
                ->where('content_hash', $article->content_hash)
                ->update([
                    'embedding' => json_encode($embedded->vectors[$index], JSON_THROW_ON_ERROR),
                    'embedding_model' => $embedded->model,
                    'embedded_hash' => $article->content_hash,
                    'embedded_at' => now(),
                ]);

            if ($written === 1) {
                $result->embedded[] = $article->slug;
            } else {
                $result->changed[] = $article->slug;
            }
        }
    }
}
