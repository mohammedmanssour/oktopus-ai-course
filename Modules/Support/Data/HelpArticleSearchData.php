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

    /**
     * The words of the user, when the question is a different text: a small model wrote it (SearchQuestionMode). The search
     * reads the exact terms from the words of the user, because a model can change a code. Null: the question is the words of the user.
     */
    public ?string $user_text = null;

    /**
     * The hypothetical answer to the question (HyDE, ADR 0054). HydeMode says how the first stage uses its vector. The
     * reranker, the keyword search, and the exact terms never read it. Null: the search uses the vector of the question.
     */
    public ?string $hypothetical_answer = null;

    /** The most articles to return. Null: `default_limit`. A value above `max_limit` becomes `max_limit`. */
    public ?int $limit = null;

    /**
     * The lowest similarity of a result. Null: `min_similarity`. The search request of the API does not accept it:
     * only the command support:articles:search and the evals set it, to measure the first stage. So a search with a
     * value here makes no reranking request (ADR 0052).
     */
    public ?float $min_similarity = null;
}
