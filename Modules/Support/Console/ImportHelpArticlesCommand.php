<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Support\Actions\ImportHelpArticles;
use Modules\Support\Exceptions\HelpArticleFileNotValidException;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\Jobs\IngestHelpArticleJob;
use Modules\Support\Models\HelpArticle;

/**
 * Imports the help article files of the Support module into the table `help_articles` (ADR 0030). A deploy runs it
 * after the migrations, and `db:seed` runs the same import for a development database. It makes no request to an
 * AI provider: after the import, it dispatches one IngestHelpArticleJob on the AI queue for each article that has no
 * current chunks (ADR 0037). That is each created article, each changed article, and each article whose earlier job
 * failed.
 */
#[Signature('support:articles:import')]
#[Description('Make the help articles in the database agree with the help article files.')]
class ImportHelpArticlesCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        try {
            $result = ImportHelpArticles::make()->handle(module_path('Support', HelpArticleFile::Directory));
        } catch (HelpArticleFileNotValidException $exception) {
            $this->error($exception->getMessage());
            $this->line('The import changed nothing.');

            return self::FAILURE;
        }

        $this->line(sprintf(
            'Help article files: %d. Created: %d. Changed: %d. The same: %d. Deleted: %d.',
            $result->files(),
            count($result->created),
            count($result->changed),
            count($result->unchanged),
            count($result->deleted),
        ));

        foreach (['Changed' => $result->changed, 'Deleted' => $result->deleted] as $label => $slugs) {
            if ($slugs !== []) {
                $this->line("{$label}: ".implode(', ', $slugs).'.');
            }
        }

        $withoutChunks = HelpArticle::query()->withoutCurrentChunks()->orderBy('slug')->pluck('id');

        if ($withoutChunks->isNotEmpty()) {
            $withoutChunks->each(fn (int $id) => IngestHelpArticleJob::dispatch($id));
            $this->line(sprintf('Help articles without current chunks: %d. One ingestion job for each article is on the AI queue.', $withoutChunks->count()));
        }

        return self::SUCCESS;
    }
}
