<?php

namespace Modules\Support\Enums;

/**
 * How much text of its article the best chunk of a block brings with it (parent text, ADR 0055, AddParentText).
 */
enum ParentTextMode: string
{
    /** The found chunks only. No query. */
    case None = 'none';

    /** The chunk before the best chunk, and the chunk after it. */
    case Neighbours = 'neighbours';

    /** Each other chunk of the article of the best chunk. An article that does not fit the block gives the neighbours. */
    case Article = 'article';

    /**
     * The mode of the configuration. A value that is not a mode is an error of the deployment, so it throws.
     */
    public static function configured(): self
    {
        return self::from((string) config('support.articles.parent.mode'));
    }
}
