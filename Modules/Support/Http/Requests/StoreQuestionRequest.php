<?php

namespace Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreQuestionRequest extends FormRequest
{
    /**
     * The most characters a question may have. It limits the input tokens of one request, and so its cost.
     */
    public const int MAX_LENGTH = 1000;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.self::MAX_LENGTH],
        ];
    }
}
