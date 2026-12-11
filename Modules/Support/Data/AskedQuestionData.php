<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * What a user gets for one question: the answer, and what is left of their daily token budget.
 */
class AskedQuestionData
{
    use AsDTO;

    public AnswerData $answer;

    public int $tokens_left_today;
}
