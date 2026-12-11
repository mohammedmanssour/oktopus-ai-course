<?php

namespace Modules\Support\Transformers;

use League\Fractal\TransformerAbstract;
use Modules\Support\Data\AskedQuestionData;

/**
 * The answer to one question, for the user who asked it. Never the name of the model.
 */
class AskedQuestionTransformer extends TransformerAbstract
{
    /**
     * @return array{text: string, is_complete: bool, usage: array{input_tokens: int, output_tokens: int}, tokens_left_today: int}
     */
    public function transform(AskedQuestionData $data): array
    {
        return [
            'text' => $data->answer->text,
            'is_complete' => $data->answer->meta->is_complete,
            'usage' => [
                'input_tokens' => $data->answer->meta->input_tokens,
                'output_tokens' => $data->answer->meta->output_tokens,
            ],
            'tokens_left_today' => $data->tokens_left_today,
        ];
    }
}
