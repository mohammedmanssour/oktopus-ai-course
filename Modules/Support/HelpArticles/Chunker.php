<?php

namespace Modules\Support\HelpArticles;

use Modules\Support\Data\ChunkData;

/**
 * Divides the text of one document into chunks (ADR 0037). It is the third stage of the ingestion: it gets the
 * text after the clean stage, and the embed stage gets its chunks. A chunker makes no request and writes nothing.
 *
 * The container gives the chunker of Oktopus (SupportServiceProvider). IngestHelpArticle uses it, so a different
 * chunker changes one binding.
 */
interface Chunker
{
    /**
     * The chunks of the text, in the sequence of the text. The positions start at 0 and have no gap. No chunk is
     * empty. A text with no content gives an empty list.
     *
     * @return list<ChunkData>
     */
    public function chunk(string $text): array;

    /**
     * The name of the chunker and each setting that changes its result. Two results compare only when these are
     * equal: the version of a retrieval run holds them (RetrievalEval).
     *
     * @return array<string, int|string>
     */
    public function settings(): array;
}
