<?php

namespace Modules\Support\Tools\Arguments;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The arguments `from` and `to` of a list tool: two dates in the time zone of the user, each one optional.
 *
 * The model writes dates as the user says them: "in October" is from 2026-10-01 to 2026-10-31 in Dubai. The
 * database stores UTC. So the range starts at the start of the `from` day and ends at the end of the `to` day,
 * both in the time zone of the user, and the query compares them in UTC. A trip at 01:30 on 1 November in Dubai
 * is a trip of November, also when it is 21:30 on 31 October in UTC.
 */
final readonly class DateRange
{
    public const string Format = 'Y-m-d';

    private function __construct(
        public ?CarbonImmutable $from,
        public ?CarbonImmutable $to,
    ) {}

    /**
     * The validation rules of the two arguments, for the rules of the tool.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:'.self::Format],
            'to' => ['nullable', 'date_format:'.self::Format],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments  the validated arguments of the tool call
     *
     * @throws ValidationException when `to` is before `from`: the SDK returns the message to the model
     */
    public static function fromArguments(array $arguments, string $timezone): self
    {
        $from = isset($arguments['from']) ? CarbonImmutable::createFromFormat(self::Format, (string) $arguments['from'], $timezone)?->startOfDay() : null;
        $to = isset($arguments['to']) ? CarbonImmutable::createFromFormat(self::Format, (string) $arguments['to'], $timezone)?->endOfDay() : null;

        if ($from !== null && $to !== null && $to->lessThan($from)) {
            throw ValidationException::withMessages(['to' => 'The to date must be the same as the from date or after it.']);
        }

        return new self($from ?: null, $to ?: null);
    }

    /**
     * Keeps the rows of the range: the column is compared in UTC, as the database stores it.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function apply(Builder $query, string $column): Builder
    {
        return $query
            ->when($this->from, fn (Builder $query, CarbonImmutable $from) => $query->where($query->qualifyColumn($column), '>=', $from->utc()))
            ->when($this->to, fn (Builder $query, CarbonImmutable $to) => $query->where($query->qualifyColumn($column), '<=', $to->utc()));
    }

    /**
     * The range in the words of a header: "from 2026-10-01 to 2026-10-31"; null without a range.
     */
    public function describe(): ?string
    {
        return match (true) {
            $this->from !== null && $this->to !== null => "from {$this->from->format(self::Format)} to {$this->to->format(self::Format)}",
            $this->from !== null => "from {$this->from->format(self::Format)}",
            $this->to !== null => "to {$this->to->format(self::Format)}",
            default => null,
        };
    }
}
