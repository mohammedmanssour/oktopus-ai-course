<?php

namespace Modules\Support\HelpArticles;

use InvalidArgumentException;
use Modules\Support\Data\ChunkData;

/**
 * A chunker that counts characters: each chunk has `size` characters at most, and the last `overlap` characters of
 * a chunk are also the start of the next chunk. With the overlap, a sentence at the end of a chunk is whole in one
 * of the two chunks.
 *
 * This is the chunker of most first examples. It knows nothing about the text: a chunk can end in the middle of a
 * sentence, of a list, or of a table. It has one rule about words: a chunk starts and ends at a space or a line
 * end, so no word is cut. A word that is longer than half of the size is cut.
 */
final readonly class FixedSizeChunker implements Chunker
{
    /**
     * @param  int  $size  the most characters of one chunk
     * @param  int  $overlap  the characters at the end of a chunk that the next chunk starts with: half of the size at most
     *
     * @throws InvalidArgumentException when the size is below 2, or the overlap is below 0 or above half of the size
     */
    public function __construct(public int $size, public int $overlap)
    {
        if ($size < 2 || $overlap < 0 || $overlap > intdiv($size, 2)) {
            throw new InvalidArgumentException("A chunk size of {$size} with an overlap of {$overlap} is not valid: the size is 2 or more, and the overlap is from 0 to half of the size.");
        }
    }

    public function chunk(string $text): array
    {
        $characters = mb_str_split(trim($text));
        $length = count($characters);
        $chunks = [];
        $start = 0;

        while ($start < $length) {
            $end = min($start + $this->size, $length);

            if ($end < $length) {
                $end = $this->endOfAWord($characters, $start, $end);
            }

            $content = trim(implode('', array_slice($characters, $start, $end - $start)));

            if ($content !== '') {
                $chunks[] = ChunkData::fromArray(['position' => count($chunks), 'content' => $content]);
            }

            if ($end === $length) {
                break;
            }

            $start = $this->startOfAWord($characters, $end - $this->overlap, $end);
        }

        return $chunks;
    }

    public function settings(): array
    {
        return ['chunker' => 'fixed-size', 'size' => $this->size, 'overlap' => $this->overlap];
    }

    /**
     * The end of the chunk: the place of the last space or line end in the second half of the chunk, or the given
     * end when that half has none. So the next start is always after this start.
     *
     * @param  list<string>  $characters
     */
    private function endOfAWord(array $characters, int $start, int $end): int
    {
        for ($index = $end; $index > $start + intdiv($this->size, 2); $index--) {
            if (self::isSpace($characters[$index])) {
                return $index;
            }
        }

        return $end;
    }

    /**
     * The start of the next chunk: the first character of the first word that starts at or after the given place,
     * or the given place when no word starts before the end of this chunk.
     *
     * @param  list<string>  $characters
     */
    private function startOfAWord(array $characters, int $from, int $end): int
    {
        if ($from === $end) {
            return $from;
        }

        for ($index = $from; $index < $end; $index++) {
            if (self::isSpace($characters[$index - 1]) && ! self::isSpace($characters[$index])) {
                return $index;
            }
        }

        return $from;
    }

    private static function isSpace(string $character): bool
    {
        return $character === ' ' || $character === "\n" || $character === "\t";
    }
}
