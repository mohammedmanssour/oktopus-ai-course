<?php

namespace Modules\Support\HelpArticles;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\Table\TableRow;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Parser\MarkdownParser;
use Modules\Support\Enums\MarkdownBlockType;

/**
 * Reads the blocks of a Markdown text: its headings, tables, lists, code, and paragraphs (ADR 0038).
 *
 * league/commonmark parses the text and gives the first and the last line of each block. The text of a block comes
 * from the source by these lines, so it is the text that the admin wrote, and not a text that code wrote again. Only
 * the blocks of the first level count: a list inside a list is a part of its item.
 *
 * Each line that is not empty is in one block. A line that the parser puts in no block, such as the definition of a
 * link, becomes a block of text. The parser gives a paragraph directly above a table as a part of the table: here,
 * it is its own block.
 */
final class MarkdownBlocks
{
    /**
     * @return list<MarkdownBlock>
     */
    public static function of(string $text): array
    {
        $lines = explode("\n", $text);
        $blocks = [];
        $next = 1;

        foreach (self::parser()->parse($text)->children() as $node) {
            if (! $node instanceof AbstractBlock || $node->getStartLine() === null || $node->getEndLine() === null || $node->getEndLine() < $node->getStartLine()) {
                continue;
            }

            $start = $node instanceof Table ? $node->getEndLine() - self::bodyRows($node) - 1 : $node->getStartLine();
            $blocks = [...$blocks, ...self::looseText($lines, $next, $start - 1), self::block($node, $lines, $start)];
            $next = $node->getEndLine() + 1;
        }

        return [...$blocks, ...self::looseText($lines, $next, count($lines))];
    }

    /**
     * @param  list<string>  $lines
     */
    private static function block(AbstractBlock $node, array $lines, int $start): MarkdownBlock
    {
        $end = (int) $node->getEndLine();
        $text = self::slice($lines, $start, $end);
        $gap = self::gap($lines, $start);

        return match (true) {
            $node instanceof Heading => new MarkdownBlock(MarkdownBlockType::Heading, $text, $gap),
            $node instanceof Table => new MarkdownBlock(MarkdownBlockType::Table, $text, $gap, array_slice($lines, $start + 1, $end - $start - 1), self::slice($lines, $start, $start + 1)),
            $node instanceof ListBlock => new MarkdownBlock(MarkdownBlockType::List, $text, $gap, self::items($node, $lines)),
            $node instanceof FencedCode, $node instanceof IndentedCode => new MarkdownBlock(MarkdownBlockType::Code, $text, $gap, explode("\n", $text)),
            default => new MarkdownBlock(MarkdownBlockType::Text, $text, $gap),
        };
    }

    /**
     * The lines from one number to another as blocks of text: one block between two empty lines.
     *
     * @param  list<string>  $lines
     * @return list<MarkdownBlock>
     */
    private static function looseText(array $lines, int $from, int $to): array
    {
        $blocks = [];
        $start = null;

        for ($line = $from; $line <= $to + 1; $line++) {
            $hasText = $line <= $to && trim($lines[$line - 1]) !== '';

            if ($hasText) {
                $start ??= $line;
            } elseif ($start !== null) {
                $blocks[] = new MarkdownBlock(MarkdownBlockType::Text, self::slice($lines, $start, $line - 1), self::gap($lines, $start));
                $start = null;
            }
        }

        return $blocks;
    }

    /**
     * The items of a list. An item goes to the line before the next item, so the items with one line end between
     * them are the text of the list.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function items(ListBlock $list, array $lines): array
    {
        $starts = [];

        foreach ($list->children() as $item) {
            if ($item instanceof AbstractBlock) {
                $starts[] = (int) $item->getStartLine();
            }
        }

        return array_map(
            fn (int $start, ?int $next): string => self::slice($lines, $start, $next === null ? (int) $list->getEndLine() : $next - 1),
            $starts,
            [...array_slice($starts, 1), null],
        );
    }

    private static function bodyRows(Table $table): int
    {
        $rows = 0;

        foreach ($table->children() as $section) {
            if ($section instanceof TableSection && $section->isBody()) {
                foreach ($section->children() as $row) {
                    $rows += $row instanceof TableRow ? 1 : 0;
                }
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function gap(array $lines, int $start): string
    {
        return $start > 1 && trim($lines[$start - 2]) === '' ? "\n\n" : "\n";
    }

    /**
     * @param  list<string>  $lines
     */
    private static function slice(array $lines, int $start, int $end): string
    {
        return implode("\n", array_slice($lines, $start - 1, $end - $start + 1));
    }

    private static function parser(): MarkdownParser
    {
        $environment = new Environment;
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new TableExtension);

        return new MarkdownParser($environment);
    }
}
