<?php

namespace Modules\Support\Conversations;

use Modules\Support\Models\ConversationSummary;

/**
 * One request for a conversation summary: the stored summary, or the reason that Oktopus refused it, and the tokens
 * of the request. A refused summary costs its tokens too.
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
    ) {}
}
