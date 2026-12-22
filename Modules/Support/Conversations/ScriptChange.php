<?php

namespace Modules\Support\Conversations;

use Closure;
use Modules\Billing\Enums\PaymentStatus;
use Modules\Billing\Models\Payment;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Exceptions\ConversationScriptNotValidException;
use Modules\Users\Models\User;

/**
 * A named change of the demo data that a conversation script makes before one of its turns: `"before":
 * "pay_unpaid_trip"`. The state of a user changes during a real conversation, and a script must be able to show
 * it: the eval then measures whether the assistant reads the newest state (ADR 0029).
 *
 * Each change returns its undo, and the runner calls it after the run, also after an error. So the demo data is
 * the same after the run as before it, and the next run of the script starts from the same state. The runner does
 * not use a database transaction for it: a rollback would also remove the rows of the context inspector and the
 * stored turns that the eval reads.
 *
 * A change writes the rows directly. It sends nothing to a payment provider: an eval never moves money.
 */
enum ScriptChange: string
{
    case PayUnpaidTrip = 'pay_unpaid_trip';

    /**
     * Makes the change for the user of the script.
     *
     * @return Closure(): void the undo of the change
     *
     * @throws ConversationScriptNotValidException when the demo data cannot take the change
     */
    public function apply(User $user): Closure
    {
        return match ($this) {
            self::PayUnpaidTrip => self::payUnpaidTrip($user),
        };
    }

    /**
     * A succeeded payment of what the unpaid trip still owes, on the card of its newest payment.
     *
     * @return Closure(): void
     */
    private static function payUnpaidTrip(User $user): Closure
    {
        $trip = ReadUserState::unpaidTripOf($user)
            ?? throw new ConversationScriptNotValidException("The user {$user->email} has no unpaid trip to pay. Run php artisan db:seed first.");

        $card = $trip->payments->sortByDesc('id')->first()
            ?? throw new ConversationScriptNotValidException("The unpaid trip {$trip->id} has no payment, so the change has no card to pay it with.");

        $payment = Payment::query()->create([
            'trip_id' => $trip->id,
            'billing_profile_id' => $card->billing_profile_id,
            'payment_method_id' => $card->payment_method_id,
            'currency' => $trip->currency,
            'amount' => $trip->final_fare?->subtract($trip->getPaidAmount()),
            'status' => PaymentStatus::Succeeded,
        ]);

        return function () use ($payment): void {
            $payment->delete();
        };
    }
}
