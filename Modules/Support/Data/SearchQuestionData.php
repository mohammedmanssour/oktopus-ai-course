<?php

namespace Modules\Support\Data;

use Modules\Support\Enums\SearchQuestionOrigin;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The search question of one message (WriteSearchQuestion, ADR 0045): the text with which code searches the help
 * articles before the prompt. It is never the text that the model answers: the prompt keeps the words of the user.
 */
class SearchQuestionData
{
    use AsDTO;

    public string $text;

    /** The words of the user, when a small model wrote the text. Null: the text has the words of the user. */
    public ?string $user_text = null;

    public SearchQuestionOrigin $origin = SearchQuestionOrigin::Own;

    /** False when the small model said that no help article can help, such as for "Thank you.". Only a valid result can say it. */
    public bool $needs_help_articles = true;

    /** The tokens of the request to the small model. 0 when no request was made, or when it failed. */
    public int $input_tokens = 0;

    public int $output_tokens = 0;

    /**
     * The words of the user as the search question.
     */
    public static function own(string $question, SearchQuestionOrigin $origin = SearchQuestionOrigin::Own): static
    {
        return static::fromArray(['text' => $question, 'origin' => $origin]);
    }
}
