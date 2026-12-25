<?php

namespace Modules\Support\Transformers;

use League\Fractal\Resource\Primitive;
use League\Fractal\TransformerAbstract;
use Modules\Support\Data\AskedQuestionData;
use Modules\Support\Data\SourceData;

/**
 * The answer to one question, for the user who asked it. Never the name of the model.
 *
 * `sources` are the help articles that the answer names, that the user can open, and that the turn retrieved (ADR
 * 0035 and ADR 0041). The app opens each one at `support/articles/{slug}`, at the anchor of its section when the
 * source has one. `no_answer` is true for a refusal: no help article answers the question, the answer has no source,
 * and the app shows the way to a support request. The text has no marker.
 */
class AskedQuestionTransformer extends TransformerAbstract
{
    /**
     * @var list<string>
     */
    protected array $defaultIncludes = ['sources'];

    /**
     * @return array{text: string, is_complete: bool, no_answer: bool, usage: array{input_tokens: int, output_tokens: int}, tokens_left_today: int}
     */
    public function transform(AskedQuestionData $data): array
    {
        return [
            'text' => $data->answer->text,
            'is_complete' => $data->answer->meta->is_complete,
            'no_answer' => $data->answer->no_answer,
            'usage' => [
                'input_tokens' => $data->answer->meta->input_tokens,
                'output_tokens' => $data->answer->meta->output_tokens,
            ],
            'tokens_left_today' => $data->tokens_left_today,
        ];
    }

    public function includeSources(AskedQuestionData $data): Primitive
    {
        return $this->primitive(array_map(fn (SourceData $source): array => $source->toResponse(), $data->answer->sources));
    }
}
