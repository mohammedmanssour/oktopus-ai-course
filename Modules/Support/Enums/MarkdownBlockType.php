<?php

namespace Modules\Support\Enums;

/**
 * The kinds of block that the chunker of the help articles knows (MarkdownBlocks, ADR 0038).
 */
enum MarkdownBlockType: string
{
    /** A heading of each level. */
    case Heading = 'heading';

    /** A table with its header row. Its parts are its rows. */
    case Table = 'table';

    /** A list, with numbers or with bullets. Its parts are its items. */
    case List = 'list';

    /** A block of code between fences or with an indent. Its parts are its lines. */
    case Code = 'code';

    /** Each other text: a paragraph, a quote, or lines that are in no block. It has no parts. */
    case Text = 'text';
}
