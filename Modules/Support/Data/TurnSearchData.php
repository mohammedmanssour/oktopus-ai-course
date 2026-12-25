<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The result of one search of the model, after the budget of its turn (TurnChunks::addSearch(), ADR 0043). Only the
 * new chunks go to the model as text.
 */
class TurnSearchData
{
    use AsDTO;

    /** @var list<FoundHelpArticleChunkData> the chunks that the turn did not have, the nearest first */
    public array $new = [];

    /** @var list<FoundHelpArticleChunkData> the chunks that the turn already had: the model reads their text above */
    public array $repeated = [];

    /** The new chunks that did not fit the budget of the turn. The model does not get them. */
    public int $left_out = 0;

    /**
     * The slugs of the articles of the repeated chunks, each one time.
     *
     * @return list<string>
     */
    public function repeatedSlugs(): array
    {
        return array_values(array_unique(array_map(fn (FoundHelpArticleChunkData $found): string => $found->chunk->article->slug, $this->repeated)));
    }
}
