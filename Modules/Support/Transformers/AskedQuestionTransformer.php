<?php

namespace Modules\Support\Transformers;

use League\Fractal\TransformerAbstract;
use Modules\Support\Data\AnswerData;

/**
 * The answer to one question, for the user who asked it. Never the name of the model.
 */
class AskedQuestionTransformer extends TransformerAbstract
{
    /**
     * @return array{text: string, is_complete: bool, usage: array{input_tokens: int, output_tokens: int}}
     */
    public function transform(AnswerData $answer): array
    {
        return [
            'text' => $answer->text,
            'is_complete' => $answer->meta->is_complete,
            'usage' => [
                'input_tokens' => $answer->meta->input_tokens,
                'output_tokens' => $answer->meta->output_tokens,
            ],
        ];
    }
}
