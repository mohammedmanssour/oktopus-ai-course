<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Actions\IngestHelpArticle;
use Modules\Support\Jobs\IngestHelpArticleJob;
use Modules\Support\Models\HelpArticle;

/**
 * Runs the ingestion of the help articles (ADR 0037): now, in this process, or on the AI queue with --queue.
 *
 * - With no argument: each article that has no current chunks. Run it one time after the first import of a new
 *   database: the seeder makes no paid request.
 * - With a slug: that article, also when its chunks are current.
 * - With --all: each article again. Use it after a change of the text that is embedded, such as the context header
 *   (ChunkData::textToEmbed()). A change of the chunker, of its settings, or of the embedding model does not need it:
 *   each article then has no current chunks.
 *
 * A chunk whose text did not change makes no request (ADR 0040), so a run with no change is free. In the output, `kept`
 * counts the texts with a vector from a stored chunk, and `embedded` the texts that went to the provider.
 */
#[Signature('support:articles:ingest
    {slug? : The slug of one help article. Without it: each article that has no current chunks}
    {--all : Ingest each help article again, also an article with current chunks}
    {--queue : Put one job for each article on the AI queue, in place of the work in this process}')]
#[Description('Divide help articles into chunks, and write a vector for each chunk. This makes paid requests to the embedding provider.')]
class IngestHelpArticlesCommand extends Command
{
    public function handle(): int
    {
        $slug = $this->argument('slug');

        if ($slug !== null && $this->option('all')) {
            $this->error('Give a slug or --all, not the two.');

            return self::INVALID;
        }

        $articles = HelpArticle::query()
            ->when($slug !== null, fn ($query) => $query->where('slug', $slug))
            ->when($slug === null && ! $this->option('all'), fn ($query) => $query->withoutCurrentChunks())
            ->orderBy('slug')
            ->get();

        if ($slug !== null && $articles->isEmpty()) {
            $this->error("No help article has the slug {$slug}.");

            return self::INVALID;
        }

        if ($articles->isEmpty()) {
            $this->line('Each help article has current chunks. No request was made.');

            return self::SUCCESS;
        }

        if ($this->option('queue')) {
            $articles->each(fn (HelpArticle $article) => IngestHelpArticleJob::dispatch($article->id));
            $this->line(sprintf('Ingestion jobs on the AI queue: %d. Read the progress with support:articles:status.', $articles->count()));

            return self::SUCCESS;
        }

        $started = microtime(true);
        $totals = ['articles' => 0, 'chunks' => 0, 'kept' => 0, 'embedded' => 0, 'requests' => 0, 'tokens' => 0, 'cost_usd' => 0.0];
        $changed = [];

        foreach ($articles as $article) {
            try {
                $result = IngestHelpArticle::make()->handle($article);
            } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
                $this->error(sprintf('The embedding request of %s failed: %s', $article->slug, $exception->getPrevious()?->getMessage() ?? $exception->getMessage()));
                $this->line(sprintf('The %d articles before it have their chunks. Run the command again for the rest.', $totals['articles']));

                return self::FAILURE;
            }

            if (! $result->written) {
                $changed[] = $result->slug;

                continue;
            }

            $this->line(sprintf('%-45s %3d chunks  %3d kept  %3d embedded  %6s tokens', $result->slug, $result->chunks, $result->kept, $result->embedded, number_format($result->tokens)));
            $totals['articles']++;
            $totals['chunks'] += $result->chunks;
            $totals['kept'] += $result->kept;
            $totals['embedded'] += $result->embedded;
            $totals['requests'] += $result->requests;
            $totals['tokens'] += $result->tokens;
            $totals['cost_usd'] += $result->cost_usd;
        }

        $this->line(sprintf(
            'Help articles ingested: %d. Chunks: %d. Kept: %d. Embedded: %d. Requests: %d. Tokens: %s. Cost: $%.6f. Time: %.1f s. Embedding model: %s.',
            $totals['articles'],
            $totals['chunks'],
            $totals['kept'],
            $totals['embedded'],
            $totals['requests'],
            number_format($totals['tokens']),
            $totals['cost_usd'],
            microtime(true) - $started,
            EmbedTexts::model(),
        ));

        if ($changed !== []) {
            $this->line('Changed during the request, with nothing written: '.implode(', ', $changed).'. Run the command again.');
        }

        return self::SUCCESS;
    }
}
