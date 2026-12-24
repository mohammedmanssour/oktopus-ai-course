<?php

namespace Modules\Support\HelpArticles;

/**
 * A text that MarkdownChunker puts in a chunk whole: a block, a row of a table, an item of a list, or a sentence.
 */
final readonly class MarkdownPiece
{
    /**
     * @param  string  $gap  the text between this piece and the piece before it, when the two are in one chunk
     * @param  string  $header  the header of the table that this row came from. A chunk that starts with the row gets it
     */
    public function __construct(
        public string $text,
        public string $gap,
        public string $header = '',
    ) {}
}
