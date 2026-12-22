<?php

namespace Modules\Support\Data;

use Modules\Support\Models\HelpArticle;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One result of a search of the help articles: the article, and its similarity to the question.
 */
class FoundHelpArticleData
{
    use AsDTO;

    /** The article, without its vector. */
    public HelpArticle $article;

    /** The similarity of the vector of the article to the vector of the question: 1 minus the cosine distance. */
    public float $similarity;
}
