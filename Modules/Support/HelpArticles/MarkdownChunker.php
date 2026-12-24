<?php

namespace Modules\Support\HelpArticles;

use InvalidArgumentException;
use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use Modules\Support\Data\ChunkData;
use Modules\Support\Enums\MarkdownBlockType;

/**
 * The chunker of the help articles (ADR 0038). It follows the structure of the Markdown: it reads the blocks of the
 * text (MarkdownBlocks), puts them together into chunks, and cuts between two blocks. The rules:
 *
 * 1. A heading starts a new chunk, and it is the first line of its chunk. Two headings with no text between them
 *    start one chunk.
 * 2. A table is one block. When a table alone is above the maximum, it is divided between two rows, and each part
 *    starts with the header row.
 * 3. A list is one block. A text that ends with a colon stays with the list or the table after it.
 * 4. A section above the maximum is divided between its blocks. A paragraph above the maximum is divided between
 *    two sentences, a list between two items, and code between two lines.
 * 5. No chunk holds a heading only. A heading at the end of the text goes into the chunk before it.
 *
 * The chunks have no overlap: each cut is at the end of a block, so the text on each side is complete.
 *
 * The maximum is in estimated tokens (ContextEstimate), the unit of the block in a prompt. Two texts can be above it:
 * one row of a table with its header, and one word. The chunker does not cut them.
 */
final readonly class MarkdownChunker implements Chunker
{
    /**
     * @param  int  $maxTokens  the most estimated tokens of one chunk
     *
     * @throws InvalidArgumentException when the maximum is below 1
     */
    public function __construct(public int $maxTokens)
    {
        if ($maxTokens < 1) {
            throw new InvalidArgumentException("A maximum of {$maxTokens} tokens for one chunk is not valid: the maximum is 1 or more.");
        }
    }

    public function chunk(string $text): array
    {
        $contents = [];

        foreach ($this->sections(MarkdownBlocks::of(trim($text))) as [$headings, $blocks]) {
            if ($blocks === []) {
                $last = array_key_last($contents);
                $content = $this->join($headings);
                $last === null ? $contents[] = $content : $contents[$last] .= "\n\n".$content;

                continue;
            }

            $contents = [...$contents, ...$this->chunksOf($headings, $blocks)];
        }

        return array_map(
            fn (int $position, string $content): ChunkData => ChunkData::fromArray(['position' => $position, 'content' => $content]),
            array_keys($contents),
            $contents,
        );
    }

    public function settings(): array
    {
        return ['chunker' => 'markdown', 'max_tokens' => $this->maxTokens];
    }

    /**
     * The size of a text in the unit of the maximum.
     */
    public static function tokens(string $text): int
    {
        return ContextEstimate::tokens(new ContextSizes(userMessages: mb_strlen($text)));
    }

    /**
     * Rule 1: each section has its headings and the blocks under them. The text before the first heading is a
     * section with no heading.
     *
     * @param  list<MarkdownBlock>  $blocks
     * @return list<array{list<MarkdownPiece>, list<MarkdownBlock>}>
     */
    private function sections(array $blocks): array
    {
        $sections = [];
        $headings = [];
        $content = [];

        foreach ($blocks as $block) {
            if ($block->type !== MarkdownBlockType::Heading) {
                $content[] = $block;

                continue;
            }

            if ($content !== []) {
                $sections[] = [$headings, $content];
                $headings = [];
                $content = [];
            }

            $headings[] = new MarkdownPiece($block->text, $block->gap);
        }

        return $headings === [] && $content === [] ? $sections : [...$sections, [$headings, $content]];
    }

    /**
     * The chunks of one section. Each piece goes into the open chunk when it fits. When it does not fit, it starts
     * the next chunk, and a piece that is too large for a chunk of its own is divided first.
     *
     * @param  list<MarkdownPiece>  $headings
     * @param  non-empty-list<MarkdownBlock>  $blocks
     * @return list<string>
     */
    private function chunksOf(array $headings, array $blocks): array
    {
        $chunks = [];
        $open = $headings;
        $hasText = false;

        foreach ($this->groups($blocks) as $group) {
            $whole = [new MarkdownPiece($this->join($group['pieces']), $group['pieces'][0]->gap)];

            if ($hasText && ! $this->fits([...$open, ...$whole])) {
                $chunks[] = $this->join($open);
                $open = [];
                $hasText = false;
            }

            foreach ($this->fits([...$open, ...$whole]) ? $whole : $group['parts'] as $piece) {
                if ($hasText && ! $this->fits([...$open, $piece])) {
                    $chunks[] = $this->join($open);
                    $open = [];
                }

                $open[] = $piece;
                $hasText = true;
            }
        }

        $chunks[] = $this->join($open);

        return $chunks;
    }

    /**
     * Rule 3: the blocks that stay together, with the parts that divide them when they are above the maximum. The
     * text that introduces a list or a table stays with the first item or the first row.
     *
     * @param  non-empty-list<MarkdownBlock>  $blocks
     * @return list<array{pieces: non-empty-list<MarkdownPiece>, parts: list<MarkdownPiece>}>
     */
    private function groups(array $blocks): array
    {
        $groups = [];
        $introduction = null;

        foreach ($blocks as $index => $block) {
            $following = $blocks[$index + 1] ?? null;

            if ($introduction === null && $block->introducesTheNextBlock() && in_array($following?->type, [MarkdownBlockType::List, MarkdownBlockType::Table], true)) {
                $introduction = $block;

                continue;
            }

            $piece = new MarkdownPiece($block->text, $block->gap);
            $parts = $this->parts($block);

            if ($introduction === null) {
                $groups[] = ['pieces' => [$piece], 'parts' => $parts];

                continue;
            }

            $first = new MarkdownPiece($introduction->text.$block->gap.($parts[0]->header === '' ? '' : $parts[0]->header."\n").$parts[0]->text, $introduction->gap, $parts[0]->header);
            $groups[] = [
                'pieces' => [new MarkdownPiece($introduction->text, $introduction->gap), $piece],
                'parts' => $this->fits([$first])
                    ? [$first, ...array_slice($parts, 1)]
                    : [...$this->parts($introduction), ...$parts],
            ];
            $introduction = null;
        }

        return $groups;
    }

    /**
     * Rules 2 and 4: the parts of a block that is above the maximum.
     *
     * @return non-empty-list<MarkdownPiece>
     */
    private function parts(MarkdownBlock $block): array
    {
        $parts = match (true) {
            $block->parts === [] => $this->sentences($block->text, $block->gap),
            $block->type === MarkdownBlockType::Table => array_map(fn (string $row): MarkdownPiece => new MarkdownPiece($row, "\n", $block->header), $block->parts),
            default => array_merge(...array_map(fn (string $part): array => $this->tokensFit($part) ? [new MarkdownPiece($part, "\n")] : $this->sentences($part, "\n"), $block->parts)),
        };

        return [new MarkdownPiece($parts[0]->text, $block->gap, $parts[0]->header), ...array_slice($parts, 1)];
    }

    /**
     * The sentences of a text. A sentence above the maximum gives its words.
     *
     * @return non-empty-list<MarkdownPiece>
     */
    private function sentences(string $text, string $gap): array
    {
        $pieces = [];

        foreach ($this->split('/(?<=[.!?؟。])(\s+)/u', $text, $gap) as $sentence) {
            $pieces = [...$pieces, ...($this->tokensFit($sentence->text) ? [$sentence] : $this->split('/(\s+)/u', $sentence->text, $sentence->gap))];
        }

        return $pieces;
    }

    /**
     * The parts of a text between the matches of the pattern. Each part keeps the space before it as its gap.
     *
     * @return non-empty-list<MarkdownPiece>
     */
    private function split(string $pattern, string $text, string $gap): array
    {
        $parts = preg_split($pattern, $text, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $pieces = [new MarkdownPiece($parts[0], $gap)];

        for ($index = 2; $index < count($parts); $index += 2) {
            $pieces[] = new MarkdownPiece($parts[$index], $parts[$index - 1]);
        }

        return $pieces;
    }

    /**
     * @param  list<MarkdownPiece>  $pieces
     */
    private function fits(array $pieces): bool
    {
        return $this->tokensFit($this->join($pieces));
    }

    private function tokensFit(string $text): bool
    {
        return self::tokens($text) <= $this->maxTokens;
    }

    /**
     * The text of the pieces. A row gets the header of its table when the piece before it is not of that table.
     *
     * @param  list<MarkdownPiece>  $pieces
     */
    private function join(array $pieces): string
    {
        $text = '';
        $header = '';

        foreach ($pieces as $index => $piece) {
            $text .= $index === 0 ? '' : $piece->gap;
            $text .= $piece->header !== '' && ($piece->header !== $header || $piece->gap !== "\n") && ! str_contains($piece->text, $piece->header) ? $piece->header."\n" : '';
            $text .= $piece->text;
            $header = $piece->header;
        }

        return trim($text, "\n");
    }
}
