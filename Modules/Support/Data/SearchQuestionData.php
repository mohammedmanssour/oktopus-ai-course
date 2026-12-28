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

    /**
     * The sub-questions of the message (DivideQuestion, ADR 0053): two or three complete questions, one for each part. The
     * search then uses them, and not the text. Empty: the message has one part, or no model divided it.
     *
     * @var list<string>
     */
    public array $parts = [];

    /** True when the small model failed to divide the message, so the search uses the complete message. */
    public bool $division_failed = false;

    /**
     * The hypothetical answer (HyDE, WriteHypotheticalAnswer, ADR 0054): an invented text in the style of a help article. The
     * first stage of the search uses its vector. It must never be in a prompt, in the log, or in a stored message. Null: the
     * step is off, not necessary, or failed.
     */
    public ?string $hypothetical_answer = null;

    /** True when the small model failed to write the hypothetical answer, so the search uses the question. */
    public bool $hypothetical_answer_failed = false;

    /** The tokens of the requests to the small models. 0 when no request was made, or when it failed. */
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
