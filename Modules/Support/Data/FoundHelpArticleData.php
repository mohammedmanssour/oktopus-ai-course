<?php

namespace Modules\Support\Data;

use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One result of a search of the help articles: the article, its best chunk, and the similarity of that chunk to the
 * question (SearchHelpArticles).
 */
class FoundHelpArticleData
{
    use AsDTO;

    /** The article, without its vector. */
    public HelpArticle $article;

    /** The nearest chunk of the article, without its vector. Its section is the place of the answer in the article. */
    public HelpArticleChunk $chunk;

    /**
     * The similarity of the nearest chunk of the article to the question: 1 minus the cosine distance. Null when the
     * keyword search found the article (ADR 0050).
     */
    public ?float $similarity = null;

    /** The score of the reranker for that chunk (ADR 0052). Null when no reranker set the order. */
    public ?float $score = null;
}
