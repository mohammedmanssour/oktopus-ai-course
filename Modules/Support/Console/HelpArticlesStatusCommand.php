<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;

/**
 * Counts the help articles with current chunks, and names the others with their age (ADR 0037 and ADR 0040). The age is
 * the time since the import last changed the article. It makes no request to an AI provider.
 *
 * An article without current chunks is normal for the time of its job: the search answers from its old chunks. The
 * command fails, and writes a warning, when one is older than support.articles.chunks.max_stale_minutes. The scheduler
 * runs it, so a job that failed on each try does not stay hidden. After a change of the chunker or of the embedding
 * model, the articles are old, so the command fails until the ingestion ends.
 */
#[Signature('support:articles:status')]
#[Description('Count the help articles with current chunks and without them, and the chunks that a search can find. Fails when an article waits too long for its chunks.')]
class HelpArticlesStatusCommand extends Command
{
    public function handle(): int
    {
        $total = HelpArticle::query()->count();
        $without = HelpArticle::query()->withoutCurrentChunks()->orderBy('slug')->get(['id', 'slug', 'updated_at']);

        $this->line(sprintf('Embedding model: %s.', EmbedTexts::model()));
        $this->line(sprintf(
            'Help articles: %d. With current chunks: %d. Without: %d. Chunks in the search: %d.',
            $total,
            $total - $without->count(),
            $without->count(),
            HelpArticleChunk::query()->searchable()->count(),
        ));

        if ($without->isEmpty()) {
            return self::SUCCESS;
        }

        $minutes = $without->mapWithKeys(fn (HelpArticle $article): array => [$article->slug => (int) $article->updated_at?->diffInMinutes(now())]);
        $this->line('Without current chunks: '.$minutes->map(fn (int $age, string $slug): string => "{$slug} ({$age} minutes)")->implode(', ').'.');

        $max = (int) config('support.articles.chunks.max_stale_minutes');
        $late = $minutes->filter(fn (int $age): bool => $age > $max);

        if ($late->isEmpty()) {
            return self::SUCCESS;
        }

        $this->error(sprintf('Above the maximum of %d minutes: %d. Run support:articles:ingest.', $max, $late->count()));
        Log::warning('Help articles wait too long for their new chunks. Run support:articles:ingest.', [
            'max_stale_minutes' => $max,
            'minutes_by_article' => $late->all(),
        ]);

        return self::FAILURE;
    }
}
