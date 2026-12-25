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
     * The seconds that the vector of a text of this purpose stays in the cache. Users ask the same questions, so a
     * repeated query makes no request (ADR 0033). A job that failed after its request runs again, so a repeated
     * document makes no request either (ADR 0040).
     */
    public function cacheSeconds(): int
    {
        return (int) config("ai.caching.embeddings.{$this->value}_seconds");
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
