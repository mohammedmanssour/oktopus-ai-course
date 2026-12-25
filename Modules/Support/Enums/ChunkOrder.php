<?php

namespace Modules\Support\Enums;

/**
 * The order of the chunks of the help articles in a block and in the result of a search (HelpArticlesBlock, ADR 0043).
 * `support.articles.context.order` selects it, and the eval `answers` measured the three.
 */
enum ChunkOrder: string
{
    /**
     * The chunks of one article together, in the sequence of the article. The article of the nearest chunk is first.
     */
    case Article = 'article';

    /** The nearest chunk first. An article can be there two times, when a chunk of another article is between. */
    case BestFirst = 'best_first';

    /** The nearest chunk last, next to the text that comes after the block. */
    case BestLast = 'best_last';

    /**
     * The order of the configuration. A value that is not an order is an error of the deployment, so it throws.
     */
    public static function configured(): self
    {
        return self::from((string) config('support.articles.context.order'));
    }
}
