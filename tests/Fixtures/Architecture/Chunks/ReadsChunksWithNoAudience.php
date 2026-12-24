<?php

namespace Tests\Fixtures\Architecture\Chunks;

use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;

/**
 * Two ways to the chunks of the help articles with no audience filter. ChunksAreReadThroughTheAudienceTest must catch
 * each one.
 */
class ReadsChunksWithNoAudience
{
    public function read(HelpArticle $article): void
    {
        HelpArticleChunk::query()->where('content', 'like', '%refund%')->get();
        $article->chunks()->get();
    }
}
