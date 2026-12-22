<?php

namespace Modules\Support\Transformers;

use League\Fractal\TransformerAbstract;
use Modules\Support\Models\HelpArticle;

/**
 * One help article, with its whole body in Markdown. The response has no vector.
 */
class HelpArticleTransformer extends TransformerAbstract
{
    /**
     * @return array{slug: string, title: string, audience: string, body: string, updated_at: ?string}
     */
    public function transform(HelpArticle $article): array
    {
        return [
            'slug' => $article->slug,
            'title' => $article->title,
            'audience' => $article->audience->value,
            'body' => $article->body,
            'updated_at' => $article->updated_at?->toIso8601String(),
        ];
    }
}
