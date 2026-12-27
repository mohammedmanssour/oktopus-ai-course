<?php

namespace Modules\Ai\Support;

use Modules\Ai\Exceptions\RerankingInputTooLargeException;

/**
 * The limits of one reranking request (ADR 0052). The tokens are the bound of EmbeddingLimits: a text of N bytes has N
 * tokens at most, and a margin. So the bound is safe, not exact, and it needs no request.
 *
 * The AI provider counts the query one time for each document. The limit of the request has the same count.
 */
final class RerankingLimits
{
    public function __construct(
        public readonly int $maxQueryTokens,
        public readonly int $maxPairTokens,
        public readonly int $maxRequestDocuments,
        public readonly int $maxRequestTokens,
    ) {}

    /**
     * The limits of the reranking model of the configuration (ai.default_for_reranking).
     */
    public static function fromConfig(): self
    {
        $provider = (string) config('ai.default_for_reranking');
        $model = "ai.providers.{$provider}.models.reranking";

        return new self(
            maxQueryTokens: (int) config("{$model}.max_query_tokens"),
            maxPairTokens: (int) config("{$model}.max_pair_tokens"),
            maxRequestDocuments: (int) config("{$model}.max_request_documents"),
            maxRequestTokens: (int) config("{$model}.max_request_tokens"),
        );
    }

    /**
     * @param  list<string>  $documents
     *
     * @throws RerankingInputTooLargeException when the request can be above a limit
     */
    public function check(string $query, array $documents): void
    {
        $queryTokens = EmbeddingLimits::maxTokensOf($query);

        if ($queryTokens > $this->maxQueryTokens) {
            throw RerankingInputTooLargeException::forLimit('The query', $queryTokens, $this->maxQueryTokens);
        }

        if (count($documents) > $this->maxRequestDocuments) {
            throw RerankingInputTooLargeException::forLimit('The request', count($documents), $this->maxRequestDocuments, 'documents');
        }

        $total = 0;

        foreach ($documents as $index => $document) {
            $pair = $queryTokens + EmbeddingLimits::maxTokensOf($document);

            if ($pair > $this->maxPairTokens) {
                throw RerankingInputTooLargeException::forLimit("The query with the document at index {$index}", $pair, $this->maxPairTokens);
            }

            $total += $pair;
        }

        if ($total > $this->maxRequestTokens) {
            throw RerankingInputTooLargeException::forLimit('The request', $total, $this->maxRequestTokens);
        }
    }
}
