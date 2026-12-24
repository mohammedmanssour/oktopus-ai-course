<?php

namespace Modules\Support\HelpArticles;

use Modules\Support\Enums\MarkdownBlockType;

/**
 * One block of a Markdown text, with the text that the author wrote (MarkdownBlocks).
 */
final readonly class MarkdownBlock
{
    /**
     * @param  string  $gap  the line ends between this block and the block before it: one, or two for an empty line
     * @param  list<string>  $parts  the rows of a table with no header, the items of a list, or the lines of a code block
     * @param  string  $header  the header row of a table and the line below it. Empty for each other block
     */
    public function __construct(
        public MarkdownBlockType $type,
        public string $text,
        public string $gap,
        public array $parts = [],
        public string $header = '',
    ) {}

    /**
     * True for a text that introduces the next block: its last character is a colon, also inside bold marks.
     */
    public function introducesTheNextBlock(): bool
    {
        return $this->type === MarkdownBlockType::Text && preg_match('/[:：][*_]*$/u', $this->text) === 1;
    }
}
