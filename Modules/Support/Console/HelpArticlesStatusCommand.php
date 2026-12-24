<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;

/**
 * Counts the help articles with current chunks, and names the others (ADR 0037). An article has current chunks when
 * the ingestion of its current text ran, with the current embedding model. It makes no request to an AI provider.
 * It fails when an article has no current chunks, so a monitor or a deploy can call it.
 */
#[Signature('support:articles:status')]
#[Description('Count the help articles with current chunks and without them, and the chunks that a search can find.')]
class HelpArticlesStatusCommand extends Command
{
    public function handle(): int
    {
        $total = HelpArticle::query()->count();
        $without = HelpArticle::query()->withoutCurrentChunks()->orderBy('slug')->pluck('slug')->all();

        $this->line(sprintf('Embedding model: %s.', EmbedTexts::model()));
        $this->line(sprintf(
            'Help articles: %d. With current chunks: %d. Without: %d. Chunks in the search: %d.',
            $total,
            $total - count($without),
            count($without),
            HelpArticleChunk::query()->searchable()->count(),
        ));

        if ($without === []) {
            return self::SUCCESS;
        }

        $this->line('Without current chunks: '.implode(', ', $without).'.');

        return self::FAILURE;
    }
}
