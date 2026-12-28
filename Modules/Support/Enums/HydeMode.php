<?php

namespace Modules\Support\Enums;

/**
 * Which vectors the first stage of the search uses for a message (HyDE, ADR 0054). A small model writes a hypothetical
 * answer to the message, and the search can use its vector. The reranker reads the words of the user in each mode.
 */
enum HydeMode: string
{
    /** The vector of the question only. No request to a small model. */
    case Off = 'off';

    /** The vector of the hypothetical answer only. */
    case Replace = 'replace';

    /** The two vectors: one list of chunks for each, and RankFusion merges the lists. */
    case Add = 'add';

    /**
     * The mode of the configuration. A value that is not a mode is an error of the deployment, so it throws.
     */
    public static function configured(): self
    {
        return self::from((string) config('support.articles.hyde.mode'));
    }
}
