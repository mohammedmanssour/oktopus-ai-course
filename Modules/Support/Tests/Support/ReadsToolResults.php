<?php

namespace Modules\Support\Tests\Support;

use Modules\Support\Tools\Results\Format;

/**
 * Reads a table of a tool result as the model reads it: the header line names the columns, and each line after it
 * is a row. A test then checks the values of a column, not the place of a character.
 */
trait ReadsToolResults
{
    /**
     * The rows of the table that starts at the header line, each one by the names of the columns.
     *
     * @return list<array<string, string>>
     */
    protected function rows(string $result, string $columns): array
    {
        $lines = explode("\n", $result);
        $start = array_search($columns, $lines, true);

        $this->assertIsInt($start, "The result has no table with the columns: {$columns}\n\n{$result}");

        $names = explode(Format::Separator, $columns);

        return array_map(
            fn (string $line): array => array_combine($names, explode(Format::Separator, $line)),
            array_values(array_filter(array_slice($lines, $start + 1), fn (string $line): bool => $line !== '')),
        );
    }

    /**
     * The values of one column of the table.
     *
     * @return list<string>
     */
    protected function column(string $result, string $columns, string $name): array
    {
        return array_column($this->rows($result, $columns), $name);
    }
}
