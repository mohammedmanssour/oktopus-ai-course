<?php

namespace Modules\Support\Conversations;

use Modules\Support\Enums\NoteSource;

/**
 * Which data of a tool does not change after the tool read it (ADR 0024). A note with stable data can keep its
 * values for the whole conversation. A note with data that changes keeps its values with a rule: call the tool
 * again before you state one. An old copy of a payment status is a wrong answer.
 *
 * This is a decision of code, not of the model, and a developer reviews it as the tool sets (ToolSet). Each tool
 * of Oktopus has its line: StableFactsTest fails for a tool without one.
 */
final class StableFacts
{
    /**
     * True for a tool whose data does not change after a read.
     *
     * @var array<string, bool>
     */
    public const array Tools = [
        // The estimate, the final fare, the times, the distance, and the cancellation reason of a trip that ended.
        'LookupTrip' => true,
        'LookupDrivenTrip' => true,
        // A list has new trips, and its sums and its paid states change.
        'ListTrips' => false,
        'ListDrivenTrips' => false,
        // A failed payment is retried, and a new payment is added.
        'LookupPayments' => false,
        // A driver changes the status many times in one day.
        'LookupDriverStatus' => false,
        // An admin adds a refund, and a support request changes its status.
        'LookupRefunds' => false,
        'ListSupportRequests' => false,
        // An admin changes a help article. A rule of an old search is not a fact that a note can keep (ADR 0041).
        'FindHelpArticles' => false,
    ];

    /**
     * Words that name data that changes, also in the result of a stable tool: a trip that has not ended, and the
     * paid state of a trip.
     *
     * @var list<string>
     */
    public const array ChangingWords = ['paid', 'unpaid', 'payment', 'payments', 'succeeded', 'failed', 'pending', 'status', 'matched', 'en route', 'in progress'];

    /**
     * True when the note is from a tool with stable data, and its text names no data that changes.
     */
    public static function isStable(ConversationNote $note): bool
    {
        if ($note->source !== NoteSource::Tool || ! (self::Tools[$note->tool] ?? false)) {
            return false;
        }

        return preg_match('/\b('.implode('|', array_map(fn (string $word): string => preg_quote($word, '/'), self::ChangingWords)).')\b/i', $note->text) !== 1;
    }
}
