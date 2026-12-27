<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Billing\Models\Payment;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Support\Tools\Results\TripDetail;
use Modules\Trips\Enums\TripCancellationReason;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * Reads one trip of the user for SupportAgent, with its payments.
 *
 * The tool starts at the user (ADR 0014), as TripsController::show() does: `$this->user->trips()`. The model
 * writes the trip id, and the model is not a credential: the id can come from the text of the user, from a
 * tool result, or from nowhere. A trip of another user and a missing trip give the same sentence, as the API
 * gives the same 404: a different sentence tells the model that the trip exists. The user comes from the action
 * that builds the agent, never from the model and never from auth(): in the draft flow, the user of the request
 * is an admin and the trip belongs to the writer.
 *
 * The tool validates its one argument, as each tool does: a trip id that is not a positive integer is a message
 * to the model, not a query for the trip 0.
 *
 * The result is text that is made for the model (TripDetail, ADR 0019), from the arrays of the trip transformer
 * and of the payment transformer: the times in the time zone of the user, the distance in kilometres, the
 * predicted and the real time in minutes, the amounts, and the newest payments. The model sees less than the
 * rider sees, and no more.
 *
 * For a cancelled trip, code searches the help articles with a fixed query for the cancellation reason, and the
 * result gets the chunks that the turn does not have (ADR 0044). The model does not decide this search: with a near
 * article in the block, it did not search. The chunks count in the budget of the turn (TurnChunks), and they are not
 * a search of the model. The tool does this only when it has the chunks of the turn: ToolSet gives them when the
 * retrieval mode has the search tool (ADR 0046).
 */
final class LookupTrip implements Tool
{
    /**
     * The most characters of a result: a cancelled trip with each time and TripDetail::MaxPayments payments, the
     * line and RuleChunks chunks of 400 tokens with their tags, and a margin. A test holds it.
     */
    public const int MaxResultCharacters = 3_900;

    /**
     * The most chunks that the result of a cancelled trip gets. Measured on 2026-12-25 (ADR 0044): the nearest chunk
     * was the correct article for each reason. With the search, the case walid-last-trip-money of the eval answers
     * got its source in 4 of 4 runs, against 0 of 3 before.
     */
    public const int RuleChunks = 2;

    public const string RuleLine = 'The help articles have these rules for a trip with this cancellation reason:';

    /**
     * @param  ?TurnChunks  $turn  the chunks of the run; null when the tool gives the trip only
     */
    public function __construct(private readonly User $user, private readonly ?TurnChunks $turn = null) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns and when to call it.
     */
    public function description(): string
    {
        return 'Reads one trip of the user by its id: the status, the times of the request, the match, the pickup, the completion, '
            .'and the cancellation, the distance, the predicted time and the real time from the pickup to the completion, the estimate, '
            .'the final fare, the cancellation reason, and the payments with their status. '
            .'Call it when the task names a trip, before you answer. When the task names no trip id, call ListTrips first to find the trip. '
            .'When the user asks about a charge or a card and names no trip, call LookupPayments.';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'trip_id' => $schema->integer()->description('The id of the trip, as the task gives it.')->required(),
        ];
    }

    /**
     * @throws ValidationException when the trip id is not a positive integer
     */
    public function handle(Request $request): string
    {
        $tripId = (int) $request->validate(['trip_id' => ['required', 'integer', 'min:1']])['trip_id'];

        try {
            $trip = $this->user->trips()->with('payments')->findOrFail($tripId);
        } catch (ModelNotFoundException) {
            return "No trip with the id {$tripId} belongs to this user.";
        }

        $payments = $trip->payments->sortByDesc('id')->values();

        return (new TripDetail(
            trip: Trip::transformer()->transform($trip),
            payments: array_values($payments->take(TripDetail::MaxPayments)->map(fn (Payment $payment): array => Payment::transformer()->transform($payment))->all()),
            allPayments: $payments->count(),
            timezone: $this->user->getTimezone(),
        ))->text().$this->rules($trip);
    }

    /**
     * The query for the rule of a cancellation. It is fixed text: it has no word of the user and no data of the trip,
     * and its vector is in the cache after the first search.
     */
    public static function ruleQuery(TripCancellationReason $reason): string
    {
        return match ($reason) {
            TripCancellationReason::RiderCancelled => 'I cancelled my trip. Does the cancellation cost money?',
            TripCancellationReason::DriverCancelled => 'My driver cancelled the trip. Do I pay?',
            TripCancellationReason::NoDriverAccepted => 'No driver accepted my trip, and Oktopus cancelled it. Do I pay?',
        };
    }

    /**
     * The chunks about the cancellation of the trip that the turn does not have, as a block after a line. A search
     * that fails gives no text: the trip is the result that the model asked for (RetrieveHelpArticles logs the failure).
     *
     * A result of the keyword search gives no text too (ADR 0050). RuleLine says that the chunks have the rule of this
     * cancellation reason, and a chunk that shares a word with the query can have the rule of a different reason.
     */
    private function rules(Trip $trip): string
    {
        if ($this->turn === null || $trip->cancellation_reason === null) {
            return '';
        }

        $retrieved = RetrieveHelpArticles::make()->handle(Channel::UserApp, self::ruleQuery($trip->cancellation_reason), self::RuleChunks);

        if ($retrieved->status === RetrievalStatus::KeywordsOnly) {
            return '';
        }

        $search = $this->turn->addSearch($retrieved->chunks, byCode: true);

        return $search->new === [] ? '' : "\n\n".self::RuleLine."\n".HelpArticlesBlock::forSearch($search);
    }
}
