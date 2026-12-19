<?php

namespace Modules\Support\Tools\Results;

use Carbon\CarbonInterface;

/**
 * The units of a tool result, the same in each result: the model reads one form for each kind of value.
 *
 * - An amount is a decimal number with two places: 44.98. The header names the currency one time.
 * - A time is the date and the minute in the time zone of the user: 2026-11-28 13:56.
 * - A duration is minutes and seconds: 14 min 39 s. The fare counts the time, so the seconds stay.
 * - A distance is kilometres with one place: 15.8 km.
 * - A row of a table is its cells between " | ", in the sequence of the header line of the table.
 *
 * The model does not convert a unit, and it does not change a time zone: each conversion is a place for an error.
 */
final class Format
{
    public const string Separator = ' | ';

    /** The cell of a value that the trip does not have yet, or that a row does not use. */
    public const string None = '-';

    /**
     * @param  ?array<string, mixed>  $money  the array of Money::transform(): `decimal` and `currency`
     */
    public static function amount(?array $money, bool $withCurrency = false): string
    {
        if ($money === null) {
            return self::None;
        }

        $amount = number_format((float) $money['decimal'], 2, '.', '');

        return $withCurrency ? $amount.' '.$money['currency'] : $amount;
    }

    public static function time(?CarbonInterface $time, string $timezone): string
    {
        return $time === null ? self::None : $time->copy()->setTimezone($timezone)->format('Y-m-d H:i');
    }

    public static function duration(int $seconds): string
    {
        return sprintf('%d min %02d s', intdiv($seconds, 60), $seconds % 60);
    }

    public static function distance(int $metres): string
    {
        return number_format($metres / 1000, 1, '.', '').' km';
    }

    /**
     * @param  list<string|int>  $cells
     */
    public static function row(array $cells): string
    {
        return implode(self::Separator, $cells);
    }

    /**
     * The line that names the currency and the time zone of each row below it. A list with two currencies names
     * the currency at each amount, and this line says so.
     *
     * @param  list<string>  $currencies  the currency of each amount in the result
     */
    public static function unitsLine(array $currencies, string $timezone): string
    {
        $currencies = array_values(array_unique($currencies));

        $amounts = count($currencies) === 1
            ? "Amounts are in {$currencies[0]}."
            : 'Each amount has its currency.';

        return "{$amounts} Times are in the time zone of the user: {$timezone}.";
    }
}
