<?php

namespace Modules\Support\Data;

use Modules\Support\Enums\RetrievalStatus;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The help articles that Oktopus retrieved for one question, before the prompt (RetrieveHelpArticles, ADR 0034).
 * The prompt gets them as a block of data (HelpArticlesBlock), and the log line of the answer names them.
 */
class RetrievedHelpArticlesData
{
    use AsDTO;

    /** @var list<FoundHelpArticleData> the articles of the block, the nearest first */
    public array $articles = [];

    /** The articles that the search found and that did not fit the maximum of the block. They are not in the prompt. */
    public int $not_fit = 0;

    /** The estimated tokens of the articles in the block. */
    public int $estimated_tokens = 0;

    public RetrievalStatus $status = RetrievalStatus::Completed;

    /**
     * A result with no article and a status.
     */
    public static function without(RetrievalStatus $status): static
    {
        return static::fromArray(['status' => $status]);
    }

    /**
     * The slugs of the articles in the block, the nearest first.
     *
     * @return list<string>
     */
    public function slugs(): array
    {
        return array_map(fn (FoundHelpArticleData $found): string => $found->article->slug, $this->articles);
    }

    /**
     * The similarity of the nearest article in the block, with 3 decimals. Null when the block has no article.
     */
    public function firstSimilarity(): ?float
    {
        return $this->articles === [] ? null : round($this->articles[0]->similarity, 3);
    }
}
