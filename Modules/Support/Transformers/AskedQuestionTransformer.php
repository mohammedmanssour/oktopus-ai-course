<?php

namespace Modules\Support\Transformers;

use League\Fractal\Resource\Primitive;
use League\Fractal\TransformerAbstract;
use Modules\Support\Data\AskedQuestionData;
use Modules\Support\Data\SourceData;

/**
 * The answer to one question, for the user who asked it. Never the name of the model.
 *
 * `sources` are the help articles that the answer names and that the user can open (ADR 0035). The app opens each
 * one at `support/articles/{slug}`. The text has no source line.
 */
class AskedQuestionTransformer extends TransformerAbstract
{
    /**
     * @var list<string>
     */
    protected array $defaultIncludes = ['sources'];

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

    public function includeSources(AskedQuestionData $data): Primitive
    {
        return $this->primitive(array_map(
            fn (SourceData $source): array => ['slug' => $source->slug, 'title' => $source->title],
            $data->answer->sources,
        ));
    }
}
