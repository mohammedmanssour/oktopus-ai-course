<?php

namespace Modules\Support\HelpArticles;

use Modules\Support\Data\ChunkCutsData;
use Modules\Support\Data\ChunkData;
use Modules\Support\Enums\MarkdownBlockType;

/**
 * Counts the chunks that a cut damaged, for each chunker (ADR 0038). A chunk goes into a prompt alone, so the count
 * reads each chunk alone: a row with no header row counts, also when the chunk before it has the header.
 */
final class ChunkCuts
{
    /**
     * @param  string  $text  the text that the chunker divided
     * @param  list<ChunkData>  $chunks
     */
    public static function of(string $text, array $chunks): ChunkCutsData
    {
        $blocks = MarkdownBlocks::of($text);

        return ChunkCutsData::fromArray([
            'tables' => self::count($blocks, MarkdownBlockType::Table, $chunks),
            'lists' => self::count($blocks, MarkdownBlockType::List, $chunks),
        ]);
    }

    /**
     * @param  list<MarkdownBlock>  $blocks
     * @param  list<ChunkData>  $chunks
     */
    private static function count(array $blocks, MarkdownBlockType $type, array $chunks): int
    {
        $blocks = array_filter($blocks, fn (MarkdownBlock $block): bool => $block->type === $type);

        return count(array_filter($chunks, fn (ChunkData $chunk): bool => array_any(
            $blocks,
            fn (MarkdownBlock $block): bool => ! str_contains($chunk->content, $type === MarkdownBlockType::Table ? $block->header : $block->text)
                && array_any($block->parts, fn (string $part): bool => str_contains("\n{$chunk->content}\n", "\n".trim($part)."\n")),
        )));
    }
}
