<?php

namespace Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Support\Data\HelpArticleSearchData;

/**
 * A search of the help articles: `question`, and an optional `limit`. The audience is not a parameter: the channel
 * of the credential selects it (ADR 0033). The minimum similarity is not a parameter either.
 */
class SearchHelpArticlesRequest extends FormRequest
{
    /**
     * The question has a minimum and a maximum length: a question of one or two characters has no meaning to
     * embed, and each search is a request that Oktopus pays for.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'min:'.config('support.articles.search.min_question_length'), 'max:'.config('support.articles.search.max_question_length')],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.config('support.articles.search.max_limit')],
        ];
    }

    public function toDTO(): HelpArticleSearchData
    {
        return HelpArticleSearchData::fromRequest($this);
    }
}
