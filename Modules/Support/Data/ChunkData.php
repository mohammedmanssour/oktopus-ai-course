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
}
