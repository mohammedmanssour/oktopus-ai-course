<?php

namespace Modules\Ai\Tests\Support;

use Laravel\Ai\Prompts\RerankingPrompt;
use Laravel\Ai\Reranking;
use Laravel\Ai\Responses\Data\RankedDocument;
use RuntimeException;

/**
 * Fake scores of a reranker that a test controls. The test gives a score for a part of each document. The default fake of
 * the SDK returns a random order. A document with no score fails the test, with the document in the error.
 */
final class FakeScores
{
    /**
     * @param  array<string, float>  $scores  by a text that the document contains
     */
    public static function fake(array $scores): void
    {
        Reranking::fake(function (RerankingPrompt $prompt) use ($scores): array {
            $results = array_map(fn (string $document, int $index): RankedDocument => new RankedDocument($index, $document, self::scoreOf($document, $scores)), $prompt->documents, array_keys($prompt->documents));
            usort($results, fn (RankedDocument $a, RankedDocument $b): int => $b->score <=> $a->score);

            return $results;
        });
    }

    /**
     * @param  array<string, float>  $scores
     */
    private static function scoreOf(string $document, array $scores): float
    {
        foreach ($scores as $text => $score) {
            if (str_contains($document, $text)) {
                return $score;
            }
        }

        throw new RuntimeException("FakeScores has no score for the document: {$document}");
    }
}
