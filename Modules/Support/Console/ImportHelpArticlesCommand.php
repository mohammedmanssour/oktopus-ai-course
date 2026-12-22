<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Support\Actions\ImportHelpArticles;
use Modules\Support\Exceptions\HelpArticleFileNotValidException;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\Jobs\EmbedHelpArticlesJob;
use Modules\Support\Models\HelpArticle;

/**
 * Imports the help article files of the Support module into the table `help_articles` (ADR 0030). A deploy runs it
 * after the migrations, and `db:seed` runs the same import for a development database. It makes no request to an
 * AI provider: when an article has no current vector after the import, it dispatches EmbedHelpArticlesJob on the
 * AI queue (ADR 0032).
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

        $withoutVector = HelpArticle::query()->withoutCurrentEmbedding()->count();

        if ($withoutVector > 0) {
            EmbedHelpArticlesJob::dispatch();
            $this->line("Help articles without a current vector: {$withoutVector}. The embedding job is on the AI queue.");
        }

        return self::SUCCESS;
    }
}
