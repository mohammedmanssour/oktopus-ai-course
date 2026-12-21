<?php

namespace Modules\Support\Conversations;

use Modules\Ai\Support\Pricing;
use Modules\Support\Models\ConversationSummary;

/**
 * One request for a conversation summary: the stored summary, or the reason that Oktopus refused it, and the tokens
 * of the request. A refused summary costs its tokens too. A stored summary has the counts of its new notes: the notes
 * that Oktopus stored, the notes whose source code changed, and the notes that were dropped (CheckConversationNotes).
 * The two cache counts are parts of the input tokens, with their own prices (ADR 0025).
 */
final readonly class SummaryAttempt
{
    public const string NotValid = 'not_valid';

    public const string InventedValues = 'invented_values';

    /**
     * @param  ?ConversationSummary  $summary  the stored summary; null for a refused summary
     * @param  ?string  $failure  why Oktopus refused the summary: NotValid or InventedValues
     */
    public function __construct(
        public ?ConversationSummary $summary,
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
        public ?string $failure = null,
        public int $notes = 0,
        public int $notesChanged = 0,
        public int $notesDropped = 0,
        public ?int $cacheReadTokens = null,
        public ?int $cacheWriteTokens = null,
    ) {}

    /**
     * The cost of the request in USD, at the prices of its model.
     */
    public function cost(Pricing $pricing): float
    {
        return $pricing->cost($this->model, $this->inputTokens, $this->outputTokens, $this->cacheReadTokens, $this->cacheWriteTokens);
    }
}
