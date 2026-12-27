<?php

namespace Tests\Fixtures\Architecture\Rerankings;

use Illuminate\Support\Collection;
use Laravel\Ai\Reranking;
use Laravel\Ai\Tools\SimilaritySearch;

/**
 * Three ways around RerankTexts. RerankingsComeFromRerankTextsTest must catch each one.
 */
class RerankingsWithTheSdk
{
    public function search(string $question, Collection $chunks, SimilaritySearch $tool): void
    {
        // Each line below is a paid request with no limits.
        Reranking::of(['Tap Pay.'])->rerank($question);
        $chunks->rerank('content', $question);
        $tool->rerank('content');
    }
}
