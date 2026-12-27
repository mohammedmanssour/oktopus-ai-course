<?php

namespace Modules\Support\Transformers;

use Illuminate\Support\Str;
use League\Fractal\TransformerAbstract;
use Modules\Support\Data\FoundHelpArticleData;

/**
 * One result of a search of the help articles: the article, a short extract of its body, the section of its best
 * chunk, and its similarity to the question. An app opens the article at the section (ADR 0039): the anchor is
 * Str::slug() of the heading. The section is null when the best chunk is the start of the article. A developer reads the similarity to understand a bad result. The page of an app does not show it.
 * It is null when the embedding provider failed and the keyword search found the article (ADR 0050). The sequence of the
 * articles is their rank. With the reranker, it is not the sequence of the similarities (ADR 0052).
 * The response has no vector.
 */
class FoundHelpArticleTransformer extends TransformerAbstract
{
    /** The most characters of the extract. */
    public const int ExtractLength = 160;

    /**
     * @return array{slug: string, title: string, audience: string, extract: string, section: ?array{heading: string, anchor: ?string}, similarity: ?float}
     */
    public function transform(FoundHelpArticleData $found): array
    {
        return [
            'slug' => $found->article->slug,
            'title' => $found->article->title,
            'audience' => $found->article->audience->value,
            'extract' => self::extract($found->article->body),
            'section' => $found->chunk->heading === null ? null : [
                'heading' => $found->chunk->heading,
                'anchor' => $found->chunk->anchor,
            ],
            'similarity' => $found->similarity === null ? null : round($found->similarity, 3),
        ];
    }

    /**
     * The start of the body as plain text: the Markdown marks of headings, lists, emphasis, code, and tables are
     * removed, and a heading ends with a period. An underscore stays: it is a part of a code such as `expired_card`.
     */
    public static function extract(string $body): string
    {
        $text = preg_replace(['/^\s*#+\s+(.+?)\s*$/m', '/^\s*(\d+\.|[-*>])\s+/m', '/\|/', '/[*`]+/'], ['$1.', ' ', ' ', ''], $body) ?? $body;

        return Str::limit(Str::squish($text), self::ExtractLength);
    }
}
