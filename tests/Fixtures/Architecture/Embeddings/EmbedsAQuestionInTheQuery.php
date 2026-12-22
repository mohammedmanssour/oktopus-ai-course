<?php

namespace Tests\Fixtures\Architecture\Embeddings;

use Illuminate\Support\Str;
use Laravel\Ai\Embeddings;
use Modules\Support\Models\HelpArticle;

/**
 * Three ways around EmbedTexts. EmbeddingsComeFromEmbedTextsTest must catch each one.
 */
class EmbedsAQuestionInTheQuery
{
    public function search(string $question): void
    {
        Embeddings::for([$question])->generate();
        Str::of($question)->toEmbeddings();
        HelpArticle::query()->whereVectorSimilarTo('embedding', $question)->get();
    }
}
