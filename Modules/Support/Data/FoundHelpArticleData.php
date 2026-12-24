<?php

namespace Modules\Support\Data;

use Modules\Support\Models\HelpArticle;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One result of a search of the help articles: the article, and the similarity of its best chunk to the question
 * (SearchHelpArticles).
 */
class FoundHelpArticleData
{
    use AsDTO;

    /** The article, without its vector. */
    public HelpArticle $article;

    /** The similarity of the nearest chunk of the article to the question: 1 minus the cosine distance. */
    public float $similarity;
}
