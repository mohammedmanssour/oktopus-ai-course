<?php

namespace Modules\Support\Tools\Results;

/**
 * One page of a list that a tool returns, and the count of all the rows that match the filter.
 *
 * The header of a list says what the model does not see: how many rows match, which of them are on this page,
 * and whether a next page exists. Without it, a full page and a complete list look the same, and the model
 * guesses. With it, the model knows that older rows exist and how many: it does not say "that is all" from
 * one page.
 */
final readonly class Page
{
    /**
     * @param  int  $number  the page, from 1
     * @param  int  $size  the most rows on one page: the limit of the tool call
     * @param  int  $matching  the rows that match the filter, on all pages
     */
    public function __construct(
        public int $number,
        public int $size,
        public int $matching,
    ) {}

    public function pages(): int
    {
        return max(1, (int) ceil($this->matching / $this->size));
    }

    /**
     * The first line of the header: "Trips 1 to 20 of 45 that match, newest first. Page 1 of 3: page 2 has
     * older trips."
     *
     * @param  string  $rows  the name of the rows in the plural, with a capital letter: Trips, Payments
     * @param  int  $onPage  the rows on this page
     */
    public function describe(string $rows, int $onPage): string
    {
        $first = ($this->number - 1) * $this->size + 1;
        $last = $first + $onPage - 1;
        $next = $this->number < $this->pages()
            ? sprintf('page %d has older %s.', $this->number + 1, strtolower($rows))
            : sprintf('no older %s match.', strtolower($rows));

        return sprintf('%s %d to %d of %d that match, newest first. Page %d of %d: %s', $rows, $first, $last, $this->matching, $this->number, $this->pages(), $next);
    }

    /**
     * The sentence for a page after the last page: the rows exist, on the pages before it.
     */
    public function afterTheLast(string $rows): string
    {
        return sprintf('Page %d has no %s. The %d %s that match are on pages 1 to %d.', $this->number, strtolower($rows), $this->matching, strtolower($rows), $this->pages());
    }
}
