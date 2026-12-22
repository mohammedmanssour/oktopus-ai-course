<?php

namespace Modules\Ai\Enums;

/**
 * What a text is for, when Oktopus makes its embedding: a document that a search finds, or a query that searches.
 *
 * The two kinds of text are different. A help article is long and states a rule; a question is short and asks for
 * one. VoyageAI takes the kind as `input_type`, and adds a short instruction before the text for each kind, so a
 * query and the document that answers it get nearer vectors. Without it, VoyageAI embeds the text as it is.
 */
enum EmbeddingPurpose: string
{
    /** A text that a search finds: a help article. */
    case Document = 'document';

    /** A text that searches: the question of a user. */
    case Query = 'query';

    /**
     * The options of the request that VoyageAI documents for this purpose. `truncation` false makes VoyageAI refuse
     * a text above the maximum input of the model, in place of a vector for the start of the text only.
     *
     * @return array{input_type: string, truncation: false}
     */
    public function providerOptions(): array
    {
        return ['input_type' => $this->value, 'truncation' => false];
    }

    /**
     * True when the vector of a text of this purpose is read from the cache, and written to it (ADR 0033). Users
     * ask the same questions, so a repeated query makes no request. A document is not cached: its vector is stored
     * in its row, and a document that changed must be sent again.
     */
    public function isCached(): bool
    {
        return $this === self::Query;
    }

    /**
     * The seconds that a request may take. A query waits for a person, so it fails fast. Documents are embedded
     * on the queue, in batches, and a batch takes longer.
     */
    public function timeoutSeconds(): int
    {
        return match ($this) {
            self::Query => 5,
            self::Document => 30,
        };
    }
}
