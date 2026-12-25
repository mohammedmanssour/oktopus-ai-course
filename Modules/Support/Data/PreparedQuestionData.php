<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * A question that passed each check of PrepareQuestion: the prompt for the model, and the help articles that the
 * prompt holds. The caller sends the prompt, and gives the articles to the log line of the answer.
 */
class PreparedQuestionData
{
    use AsDTO;

    /** The prompt, as the model gets it and as the SDK stores it. */
    public string $prompt;

    /** The help articles in the prompt, and how their retrieval ended. */
    public RetrievedHelpArticlesData $articles;

    /** The text with which code searched these help articles (ADR 0045). The prompt has the words of the user. */
    public SearchQuestionData $search;
}
