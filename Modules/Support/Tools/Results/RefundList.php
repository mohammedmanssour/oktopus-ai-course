<?php

namespace Modules\Support\Tools\Results;

/**
 * The result of LookupRefunds: the refunds of the payments of one trip, as a table that is made for the model
 * (ADR 0019).
 *
 * The rows come from the arrays of the refund transformer, the arrays that the admin API gives an admin. A rider
 * does not see refunds in the API, so only the tool sets of the draft answers have this tool: an admin reads a
 * draft before the writer gets it (ADR 0020). The state of a refund is the one fact that the writer asks about
 * ("when does it arrive?"): confirmed means that the payment provider accepted it.
 */
final readonly class RefundList
{
    public const string Columns = 'time | payment | amount | state';

    /**
     * @param  list<array<string, mixed>>  $refunds  the array of RefundTransformer::transform() of each refund of the trip, newest first
     */
    public function __construct(
        private int $tripId,
        private array $refunds,
        private string $timezone,
    ) {}

    public function text(): string
    {
        if ($this->refunds === []) {
            return "Trip {$this->tripId} has no refund.";
        }

        $currencies = array_map(fn (array $refund): string => $refund['currency'], $this->refunds);
        $withCurrency = count(array_unique($currencies)) > 1;

        return implode("\n", [
            sprintf('Trip %d. Refunds: %d, newest first.', $this->tripId, count($this->refunds)),
            Format::unitsLine($currencies, $this->timezone),
            'confirmed: the payment provider accepted the refund. waiting: the payment provider has not answered yet.',
            '',
            self::Columns,
            ...array_map(fn (array $refund): string => Format::row([
                Format::time($refund['created_at'], $this->timezone),
                $refund['payment_id'],
                Format::amount($refund['amount'], $withCurrency),
                $refund['is_confirmed'] ? 'confirmed' : 'waiting',
            ]), $this->refunds),
        ]);
    }
}
