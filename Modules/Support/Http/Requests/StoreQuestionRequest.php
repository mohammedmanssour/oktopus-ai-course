<?php

namespace Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Support\Data\QuestionData;

class StoreQuestionRequest extends FormRequest
{
    /**
     * The most characters a question may have. It limits the input tokens of one request, and so its cost.
     */
    public const int MAX_LENGTH = 1000;

    /**
     * The trip is optional: the app sends it when the user asks from the screen of a trip. The request checks
     * only that it is a number. AskQuestion checks that it is a trip of the user.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.self::MAX_LENGTH],
            'trip_id' => ['nullable', 'integer'],
        ];
    }

    public function toDTO(): QuestionData
    {
        return QuestionData::fromRequest($this);
    }
}
