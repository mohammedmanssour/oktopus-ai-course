<?php

namespace Modules\Support\HelpArticles;

/**
 * The name and the settings of a chunker as one text, such as "chunker=markdown max_tokens=400 min_tokens=40"
 * (ADR 0039). Each chunk stores it. A chunk with a different version came from an old setting, so
 * HelpArticle::withoutCurrentChunks() finds its article.
 */
final class ChunkerVersion
{
    /**
     * The version of the chunker that the container gives now.
     */
    public static function current(): string
    {
        return self::of(app(Chunker::class));
    }

    public static function of(Chunker $chunker): string
    {
        $settings = $chunker->settings();

        return implode(' ', array_map(fn (string $name, int|string $value): string => "{$name}={$value}", array_keys($settings), $settings));
    }
}
