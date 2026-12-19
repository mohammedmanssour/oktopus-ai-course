<?php

namespace Modules\Support\Tools\Results;

/**
 * The result of LookupPayments: one page of the payments of the user, as a table that is made for the model
 * (ADR 0019).
 *
 * The rows come from the arrays of the payment transformer, the arrays that the API gives the rider, and the id of
 * the trip of each payment. The header says how many payments match and which page this is, so the model knows
 * that older payments exist.
 */
final readonly class PaymentList
{
    public const string Columns = 'time | trip | amount | status';

    /**
     * @param  list<array<string, mixed>>  $payments  the array of PaymentTransformer::transform() of each payment of the page, newest first, with `trip_id`
     * @param  ?string  $filter  the filter in words; null for each payment
     */
    public function __construct(
        private array $payments,
        private Page $page,
        private ?string $filter,
        private string $timezone,
    ) {}

    public function text(): string
    {
        $currencies = array_map(fn (array $payment): string => $payment['currency'], $this->payments);
        $withCurrency = count(array_unique($currencies)) > 1;

        return implode("\n", [
            $this->page->describe('Payments', count($this->payments)),
            'Filter: '.($this->filter ?? 'none, each payment of the user').'.',
            Format::unitsLine($currencies, $this->timezone),
            '',
            self::Columns,
            ...array_map(fn (array $payment): string => Format::row([
                Format::time($payment['created_at'], $this->timezone),
                $payment['trip_id'],
                Format::amount($payment['amount'], $withCurrency),
                $payment['status'],
            ]), $this->payments),
        ]);
    }
}
