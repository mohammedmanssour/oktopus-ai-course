<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One chunk that a chunker made from the text of a document, before its vector exists.
 */
class ChunkData
{
    use AsDTO;

    /** The place of the chunk in its document, from 0. */
    public int $position;

    /** The text of the chunk. It is never empty. */
    public string $content;

    /**
     * The heading of the section where the chunk starts, as plain text. Null for the text before the first heading,
     * and for a chunker that does not read headings.
     */
    public ?string $heading = null;

    /** The name of that section in a link, such as "the-cost". Null when the chunk has no heading. */
    public ?string $anchor = null;

    /** The place of that section in its document, from 0. */
    public int $section_position = 0;

    /**
     * The text that the embedding model gets: the context header, then the content (ADR 0039). The header is the title
     * of the document and the heading of the section: "Cancel a trip as a rider > The cost of a cancellation". The
     * content alone goes into the prompt, because the block already gives the title of the article.
     */
    public function textToEmbed(string $title): string
    {
        return $this->contextHeader($title)."\n\n".$this->content;
    }

    public function contextHeader(string $title): string
    {
        return $this->heading === null ? $title : "{$title} > {$this->heading}";
    }
}
