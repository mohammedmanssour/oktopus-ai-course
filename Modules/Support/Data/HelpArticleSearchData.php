<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * A search of the help articles: the question of the user, and the most articles to return. A value that is null
 * takes its value from the configuration `support.articles.search`.
 */
class HelpArticleSearchData
{
    use AsDTO;

    /** The question, in the words of the user. */
    public string $question;

    /** The most articles to return. Null: `default_limit`. A value above `max_limit` becomes `max_limit`. */
    public ?int $limit = null;

    /**
     * The lowest similarity of a result. Null: `min_similarity`. The search request of the API does not accept it:
     * only the command support:articles:search sets it, to measure the scores.
     */
    public ?float $min_similarity = null;
}
