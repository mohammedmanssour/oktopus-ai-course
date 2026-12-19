<?php

namespace Modules\Support\Tools\Results;

/**
 * The result of LookupDriverStatus: the driver status of the user now, and its newest changes, as lines that are
 * made for the model (ADR 0019).
 *
 * The status and the time of each line come from the array of the driver status transformer, the array that the
 * driver API gives the driver. The status history is insert-only (ADR 0007): a row has the status and the time of
 * the change, and no reason. The result says so, because "why did the app set me offline" is the question, and a
 * model without that sentence invents a reason.
 */
final readonly class DriverStatusHistory
{
    /** The most status changes in the result. A driver with more changes gets the newest, and the count of all. */
    public const int MaxChanges = 10;

    public const string Columns = 'time | status';

    /**
     * @param  array<string, mixed>  $current  the array of DriverStatusTransformer::transform() of the driver status now
     * @param  list<array<string, mixed>>  $changes  the same array for each newest change, newest first, at most MaxChanges
     * @param  int  $allChanges  the changes of the history, also the ones that are not in the list
     */
    public function __construct(
        private array $current,
        private array $changes,
        private int $allChanges,
        private string $timezone,
    ) {}

    public function text(): string
    {
        $since = $this->current['since'] === null ? '' : ', since '.Format::time($this->current['since'], $this->timezone);

        $lines = [
            "Driver status now: {$this->current['status']}{$since}.",
            "Times are in the time zone of the user: {$this->timezone}.",
            'online: the driver waits for trip requests. busy: the driver has a trip. offline: the driver gets no trip requests.',
            'The history records each status and its time. It does not record the reason of a change.',
            '',
        ];

        if ($this->changes === []) {
            return implode("\n", [...$lines, 'Status changes: none. A driver with no change is offline.']);
        }

        $header = count($this->changes) === $this->allChanges
            ? sprintf('Status changes: %d, newest first.', $this->allChanges)
            : sprintf('Status changes: %d. The %d newest are below.', $this->allChanges, count($this->changes));

        return implode("\n", [
            ...$lines,
            $header,
            self::Columns,
            ...array_map(fn (array $change): string => Format::row([
                Format::time($change['since'], $this->timezone),
                $change['status'],
            ]), $this->changes),
        ]);
    }
}
